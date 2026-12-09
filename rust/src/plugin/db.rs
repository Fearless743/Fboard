//! Narrow DB helper layer for native plugin code.
//!
//! Only single SELECT/WITH and INSERT/UPDATE/DELETE statements are allowed;
//! parameters are always bound (never interpolated) and both entry points run
//! under a 5 second timeout.

use std::time::Duration;

use futures_util::StreamExt;
use sqlx::mysql::{MySql, MySqlArguments, MySqlPool, MySqlTypeInfo};
use sqlx::{Column, Row, Type, ValueRef};
use tokio::time::timeout;

/// Statement timeout shared by `query` and `execute`.
const STATEMENT_TIMEOUT: Duration = Duration::from_secs(5);
/// `query` refuses result sets larger than this.
const MAX_QUERY_ROWS: usize = 500;

/// Explicit DDL keyword set rejected by `validate_execute_sql`.
///
/// The leading-keyword check already blocks DDL on its own; the set is declared
/// anyway so the rejection rule is visible at the call site.
const DDL_KEYWORDS: &[&str] = &[
    "CREATE", "ALTER", "DROP", "TRUNCATE", "RENAME", "GRANT", "REVOKE", "LOCK", "UNLOCK",
];

#[derive(Clone)]
pub struct PluginDb {
    pool: MySqlPool,
}

impl PluginDb {
    pub fn new(pool: MySqlPool) -> Self {
        Self { pool }
    }

    /// Run a single SELECT/WITH statement and return rows as value pairs.
    pub async fn query(
        &self,
        sql: &str,
        params: &[PluginDbValue],
    ) -> anyhow::Result<Vec<PluginDbRow>> {
        validate_query_sql(sql)?;
        let fetched = timeout(STATEMENT_TIMEOUT, async {
            let mut statement = sqlx::query(sql);
            for param in params {
                statement = param.clone().bind(statement);
            }
            let mut rows = Vec::new();
            let mut stream = statement.fetch(&self.pool);
            while let Some(row) = stream.next().await {
                let row = row?;
                if rows.len() >= MAX_QUERY_ROWS {
                    anyhow::bail!("query returned more than {MAX_QUERY_ROWS} rows");
                }
                rows.push(row_to_plugin_row(&row)?);
            }
            Ok(rows)
        })
        .await
        .map_err(|_| {
            anyhow::anyhow!("db query timed out after {}s", STATEMENT_TIMEOUT.as_secs())
        })??;
        Ok(fetched)
    }

    /// Run a single INSERT/UPDATE/DELETE statement and return rows affected.
    pub async fn execute(&self, sql: &str, params: &[PluginDbValue]) -> anyhow::Result<u64> {
        validate_execute_sql(sql)?;
        let affected = timeout(STATEMENT_TIMEOUT, async {
            let mut statement = sqlx::query(sql);
            for param in params {
                statement = param.clone().bind(statement);
            }
            statement
                .execute(&self.pool)
                .await
                .map(|result| result.rows_affected())
        })
        .await
        .map_err(|_| {
            anyhow::anyhow!(
                "db execute timed out after {}s",
                STATEMENT_TIMEOUT.as_secs()
            )
        })??;
        Ok(affected)
    }
}

#[derive(Debug, Clone, PartialEq)]
pub enum PluginDbValue {
    Null,
    Bool(bool),
    Int(i64),
    UInt(u64),
    Float(f64),
    Text(String),
    Bytes(Vec<u8>),
}

impl PluginDbValue {
    /// Bind this value into a sqlx statement (parameters are never interpolated).
    fn bind<'q>(
        self,
        statement: sqlx::query::Query<'q, MySql, MySqlArguments>,
    ) -> sqlx::query::Query<'q, MySql, MySqlArguments> {
        match self {
            PluginDbValue::Null => statement.bind(None::<i64>),
            PluginDbValue::Bool(value) => statement.bind(value),
            PluginDbValue::Int(value) => statement.bind(value),
            PluginDbValue::UInt(value) => statement.bind(value),
            PluginDbValue::Float(value) => statement.bind(value),
            PluginDbValue::Text(value) => statement.bind(value),
            PluginDbValue::Bytes(value) => statement.bind(value),
        }
    }
}

pub type PluginDbRow = Vec<(String, PluginDbValue)>;

/// Single allowed statement words for `query`.
const QUERY_KEYWORDS: &[&str] = &["SELECT", "WITH"];
/// Single allowed statement words for `execute`.
const EXECUTE_KEYWORDS: &[&str] = &["INSERT", "UPDATE", "DELETE"];

pub fn validate_query_sql(sql: &str) -> anyhow::Result<()> {
    validate_sql(sql, QUERY_KEYWORDS)
}

pub fn validate_execute_sql(sql: &str) -> anyhow::Result<()> {
    validate_sql(sql, EXECUTE_KEYWORDS)?;
    if DDL_KEYWORDS
        .iter()
        .any(|word| word.eq_ignore_ascii_case(&first_keyword(sql).unwrap_or_default()))
    {
        anyhow::bail!("DDL statements are not allowed in execute");
    }
    Ok(())
}

/// Shared validator: single statement, no comment markers, leading keyword in `allowed`.
///
/// Comment limitation: `--` and `/*` are rejected anywhere in the text, including inside
/// string literals. Legit SQL that embeds those substrings in a value is refused too;
/// comments are not stripped and re-validated (that would need a real parser), so this
/// side of the check is deliberately blunt.
fn validate_sql(sql: &str, allowed: &[&str]) -> anyhow::Result<()> {
    let trimmed = sql.trim();
    if trimmed.is_empty() {
        anyhow::bail!("empty SQL statement");
    }
    if trimmed.contains("--") || trimmed.contains("/*") {
        anyhow::bail!("SQL comments are not allowed");
    }
    // A single trailing semicolon is fine; anything after another semicolon makes
    // this a multi-statement (rejected).
    let body = trimmed.strip_suffix(';').unwrap_or(trimmed);
    if body.contains(';') {
        anyhow::bail!("multi-statement SQL is not allowed");
    }
    let keyword = first_keyword(trimmed).ok_or_else(|| anyhow::anyhow!("invalid SQL statement"))?;
    if !allowed
        .iter()
        .any(|word| word.eq_ignore_ascii_case(&keyword))
    {
        anyhow::bail!("expected {} statement, got {keyword}", allowed[0]);
    }
    Ok(())
}

/// First whitespace-delimited word, uppercased.
fn first_keyword(sql: &str) -> Option<String> {
    sql.split_whitespace()
        .next()
        .map(|word| word.to_ascii_uppercase())
}

/// Column category used to pick the typed decode.
#[derive(Debug, PartialEq)]
enum Class {
    Bool,
    UInt,
    Int,
    Float,
    Text,
    Bytes,
}
/// Map a sqlx MySQL column type onto {@link Class} using sqlx's own compatibility
/// rules (unsigned ints before signed, strings before blobs).
fn classify(ty: &MySqlTypeInfo) -> Class {
    // MySQL BOOLEAN is TINYINT(1) UNSIGNED, matched exactly to stay out of the int path.
    if *ty == <bool as Type<MySql>>::type_info() {
        return Class::Bool;
    }
    if <u64 as Type<MySql>>::compatible(ty) {
        return Class::UInt;
    }
    if <i64 as Type<MySql>>::compatible(ty) {
        return Class::Int;
    }
    if <f64 as Type<MySql>>::compatible(ty) {
        return Class::Float;
    }
    if <String as Type<MySql>>::compatible(ty) {
        return Class::Text;
    }
    if <Vec<u8> as Type<MySql>>::compatible(ty) {
        return Class::Bytes;
    }
    // Unknown types are best-effort decoded as Text by row_to_plugin_row.
    Class::Text
}

/// Convert one sqlx row into a plugin row.
fn row_to_plugin_row(row: &sqlx::mysql::MySqlRow) -> anyhow::Result<PluginDbRow> {
    let mut out = Vec::with_capacity(row.len());
    for index in 0..row.len() {
        let name = row.column(index).name().to_string();
        if row.try_get_raw(index).map(|v| v.is_null()).unwrap_or(false) {
            out.push((name, PluginDbValue::Null));
            continue;
        }
        let value = match classify(row.column(index).type_info()) {
            Class::Bool => PluginDbValue::Bool(
                row.try_get(index)
                    .map_err(|e| anyhow::anyhow!("decode {name}: {e}"))?,
            ),
            Class::UInt => PluginDbValue::UInt(
                row.try_get(index)
                    .map_err(|e| anyhow::anyhow!("decode {name}: {e}"))?,
            ),
            Class::Int => PluginDbValue::Int(
                row.try_get(index)
                    .map_err(|e| anyhow::anyhow!("decode {name}: {e}"))?,
            ),
            Class::Float => PluginDbValue::Float(
                row.try_get(index)
                    .map_err(|e| anyhow::anyhow!("decode {name}: {e}"))?,
            ),
            Class::Text => {
                // Best effort for types sqlx has no plugin mapping for: decode as
                // bytes and fall back to a UTF-8-lossy string.
                match row.try_get::<String, _>(index) {
                    Ok(text) => PluginDbValue::Text(text),
                    Err(_) => PluginDbValue::Text(
                        String::from_utf8_lossy(
                            &row.try_get::<Vec<u8>, _>(index)
                                .map_err(|e| anyhow::anyhow!("decode {name}: {e}"))?,
                        )
                        .into_owned(),
                    ),
                }
            }
            Class::Bytes => PluginDbValue::Bytes(
                row.try_get(index)
                    .map_err(|e| anyhow::anyhow!("decode {name}: {e}"))?,
            ),
        };
        out.push((name, value));
    }
    Ok(out)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn accepts_single_query_statements() {
        for sql in [
            "SELECT 1",
            "select 1",
            "  SELECT 1  ",
            "WITH x AS (SELECT 1) SELECT * FROM x",
            "select 1 ;",
            "  SELECT 1 ; ",
        ] {
            assert!(validate_query_sql(sql).is_ok(), "{sql}");
        }
    }

    #[test]
    fn rejects_non_query_statements() {
        for sql in [
            "",
            "   ",
            "INSERT INTO t VALUES (1)",
            "UPDATE t SET a = 1",
            "DELETE FROM t WHERE id = 1",
            "DROP TABLE t",
            "CREATE TABLE t (a INT)",
            "TRUNCATE TABLE t",
            "RENAME TABLE a TO b",
            "GRANT SELECT ON t TO u",
            "REVOKE SELECT ON t FROM u",
            "ALTER TABLE t ADD a INT",
            "SET @x = 1",
            "SHOW TABLES",
            "BEGIN",
            "COMMIT",
            "SELECT 1; SELECT 2",
            "SELECT 1;;",
            "; SELECT 1",
            "-- SELECT 1",
            "SELECT /* c */ 1",
            "SELECT a -- note FROM t",
            "SELECT 'a--b'",
        ] {
            assert!(validate_query_sql(sql).is_err(), "{sql}");
        }
    }

    #[test]
    fn accepts_single_execute_statements() {
        for sql in [
            "INSERT INTO t VALUES (1)",
            "insert into t values (1)",
            "  UPDATE t SET a = 1 WHERE b = 2",
            "DELETE FROM t WHERE id = 1",
            "INSERT INTO t (a) VALUES (1);",
            "  delete from t ;",
        ] {
            assert!(validate_execute_sql(sql).is_ok(), "{sql}");
        }
    }

    #[test]
    fn rejects_non_execute_statements() {
        for sql in [
            "",
            "SELECT 1",
            "WITH x AS (SELECT 1) SELECT * FROM x",
            "CREATE TABLE t (a INT)",
            "ALTER TABLE t ADD a INT",
            "DROP TABLE t",
            "TRUNCATE TABLE t",
            "RENAME TABLE a TO b",
            "GRANT SELECT ON t TO u",
            "REVOKE SELECT ON t FROM u",
            "SET @x = 1",
            "SELECT 1; DROP TABLE t",
            "INSERT INTO t VALUES (1); SELECT 1",
            "-- INSERT INTO t VALUES (1)",
            "INSERT INTO t VALUES (1) /* x */",
            "INSERT INTO t VALUES (1);;",
        ] {
            assert!(validate_execute_sql(sql).is_err(), "{sql}");
        }
    }

    #[test]
    fn classifies_sqlx_column_types() {
        assert_eq!(classify(&<bool as Type<MySql>>::type_info()), Class::Bool);
        assert_eq!(classify(&<u64 as Type<MySql>>::type_info()), Class::UInt);
        assert_eq!(classify(&<i64 as Type<MySql>>::type_info()), Class::Int);
        assert_eq!(classify(&<f64 as Type<MySql>>::type_info()), Class::Float);
        assert_eq!(classify(&<String as Type<MySql>>::type_info()), Class::Text);
        assert_eq!(
            classify(&<Vec<u8> as Type<MySql>>::type_info()),
            Class::Bytes
        );
    }

    #[tokio::test]
    async fn live_db_roundtrip() {
        let Ok(url) = std::env::var("FBOARD_TEST_DATABASE_URL") else {
            return;
        };
        let pool = sqlx::mysql::MySqlPoolOptions::new()
            .connect(&url)
            .await
            .unwrap();
        let db = PluginDb::new(pool.clone());
        let table = format!("fboard_plugin_db_test_{}_x", crate::util::random_chars(8));

        sqlx::query(&format!(
            "CREATE TABLE {table} (id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, \
             name VARCHAR(64) NOT NULL, flag TINYINT(1), amount DOUBLE, payload BLOB, \
             note VARCHAR(16) NULL) ENGINE=InnoDB"
        ))
        .execute(&pool)
        .await
        .unwrap();

        let inserted = db
            .execute(
                &format!("INSERT INTO {table} (name, flag, amount, payload, note) VALUES (?, ?, ?, ?, ?)"),
                &[
                    PluginDbValue::Text("db-helper".into()),
                    PluginDbValue::Bool(true),
                    PluginDbValue::Float(1.5),
                    PluginDbValue::Bytes(vec![1, 2, 3]),
                    PluginDbValue::Null,
                ],
            )
            .await
            .unwrap();
        assert_eq!(inserted, 1);

        let rows = db
            .query(
                &format!("SELECT id, name, flag, amount, payload, note FROM {table}"),
                &[],
            )
            .await
            .unwrap();
        assert_eq!(rows.len(), 1);
        let row = &rows[0];
        assert_eq!(row[0], ("id".to_string(), PluginDbValue::Int(1)));
        assert_eq!(
            row[1],
            ("name".to_string(), PluginDbValue::Text("db-helper".into()))
        );
        assert_eq!(row[2], ("flag".to_string(), PluginDbValue::Bool(true)));
        assert_eq!(row[3], ("amount".to_string(), PluginDbValue::Float(1.5)));
        assert_eq!(
            row[4],
            ("payload".to_string(), PluginDbValue::Bytes(vec![1, 2, 3]))
        );
        assert_eq!(row[5], ("note".to_string(), PluginDbValue::Null));

        // The >500 row cap is enforced while streaming, before materializing the set.
        let tuples: Vec<String> = (0..MAX_QUERY_ROWS + 1).map(|i| format!("({i})")).collect();
        let sql = format!("INSERT INTO {table} (id) VALUES {}", tuples.join(","));
        let params: Vec<PluginDbValue> = (0..MAX_QUERY_ROWS + 1)
            .map(|i| PluginDbValue::Int(i as i64))
            .collect();
        db.execute(&sql, &params).await.unwrap();
        let err = db
            .query(&format!("SELECT id FROM {table} ORDER BY id"), &[])
            .await
            .unwrap_err();
        assert!(err.to_string().contains("500"), "{err}");

        sqlx::query(&format!("DROP TABLE {table}"))
            .execute(&pool)
            .await
            .unwrap();
    }
}
