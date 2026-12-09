//! Versioned, repeatable schema migrations.

use std::str::FromStr;

use sqlx::mysql::{MySqlConnectOptions, MySqlPoolOptions};
use sqlx::{Connection, MySqlPool};

pub struct Migration {
    pub version: &'static str,
    pub up: &'static str,
    pub down: &'static str,
}

pub const MIGRATIONS: &[Migration] = &[Migration {
    version: "001_schema",
    up: include_str!("../migrations/001_schema.sql"),
    down: include_str!("../migrations/001_schema.down.sql"),
}];

const LEDGER_DDL: &str = r#"
CREATE TABLE IF NOT EXISTS `v2_rust_migrations` (
  `version` varchar(191) NOT NULL,
  `checksum` varchar(64) NOT NULL,
  `applied_at` bigint NOT NULL,
  PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
"#;

/// Minimal critical columns per table, verified against `migrations/001_schema.sql`
/// (`v2_user` L643+, `v2_order` L299+, `v2_server_machine` L447+,
/// `personal_access_tokens` L31+). Status only reports missing ones.
const CRITICAL_COLUMNS: &[(&str, &[&str])] = &[
    (
        "v2_user",
        &[
            "id",
            "email",
            "password",
            "uuid",
            "token",
            "group_id",
            "plan_id",
            "expired_at",
            "banned",
            "is_admin",
            "created_at",
            "updated_at",
        ],
    ),
    (
        "v2_order",
        &[
            "id",
            "user_id",
            "plan_id",
            "type",
            "period",
            "trade_no",
            "total_amount",
            "status",
            "created_at",
            "updated_at",
        ],
    ),
    (
        "v2_server_machine",
        &[
            "id",
            "name",
            "token",
            "is_active",
            "last_seen_at",
            "load_status",
            "created_at",
            "updated_at",
        ],
    ),
    (
        "personal_access_tokens",
        &[
            "id",
            "tokenable_type",
            "tokenable_id",
            "name",
            "token",
            "abilities",
            "last_used_at",
            "expires_at",
            "created_at",
            "updated_at",
        ],
    ),
];

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Direction {
    Up,
    Down,
    Status,
}

impl FromStr for Direction {
    type Err = anyhow::Error;

    fn from_str(value: &str) -> Result<Self, Self::Err> {
        match value.to_ascii_lowercase().as_str() {
            "up" | "" => Ok(Self::Up),
            "down" | "rollback" => Ok(Self::Down),
            "status" | "list" => Ok(Self::Status),
            other => anyhow::bail!("unknown migration direction: {other}"),
        }
    }
}

fn checksum(sql: &str) -> String {
    use sha2::{Digest, Sha256};
    hex::encode(Sha256::digest(sql.as_bytes()))
}

/// True when the ledger checksum still matches the current migration SQL.
fn checksum_status(stored: &str, current: &str) -> bool {
    stored == current
}

/// Expected columns absent from `actual`, in expected order (case-insensitive).
fn missing_columns<'a>(expected: &[&'a str], actual: &[String]) -> Vec<&'a str> {
    expected
        .iter()
        .copied()
        .filter(|col| !actual.iter().any(|a| a.eq_ignore_ascii_case(col)))
        .collect()
}

async fn actual_columns(pool: &MySqlPool, table: &str) -> anyhow::Result<Vec<String>> {
    Ok(sqlx::query_scalar(
        "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.columns \
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
    )
    .bind(table)
    .fetch_all(pool)
    .await?)
}

async fn ensure_database(database_url: &str) -> anyhow::Result<()> {
    let options = MySqlConnectOptions::from_str(database_url)?;
    let database = options.get_database().unwrap_or("").to_string();
    if database.is_empty() {
        return Ok(());
    }
    let server_url = database_url
        .rsplit_once('/')
        .map(|(prefix, _)| format!("{prefix}/"))
        .unwrap_or_else(|| database_url.to_string());
    let mut conn = match sqlx::MySqlConnection::connect(&server_url).await {
        Ok(conn) => conn,
        Err(err) => {
            tracing::warn!(error = %err, "cannot connect to MySQL server to create database");
            return Ok(());
        }
    };
    sqlx::query(&format!(
        "CREATE DATABASE IF NOT EXISTS `{}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
        database.replace('`', "")
    ))
    .execute(&mut conn)
    .await?;
    Ok(())
}

pub async fn connect(database_url: &str) -> anyhow::Result<MySqlPool> {
    ensure_database(database_url).await?;
    Ok(MySqlPoolOptions::new()
        .max_connections(2)
        .connect(database_url)
        .await?)
}

async fn applied(pool: &MySqlPool, version: &str) -> anyhow::Result<bool> {
    let row: Option<i64> =
        sqlx::query_scalar("SELECT 1 FROM v2_rust_migrations WHERE version = ? LIMIT 1")
            .bind(version)
            .fetch_optional(pool)
            .await?;
    Ok(row.is_some())
}

async fn stored_checksum(pool: &MySqlPool, version: &str) -> anyhow::Result<Option<String>> {
    let row: Option<String> =
        sqlx::query_scalar("SELECT checksum FROM v2_rust_migrations WHERE version = ? LIMIT 1")
            .bind(version)
            .fetch_optional(pool)
            .await?;
    Ok(row)
}

pub async fn run(pool: &MySqlPool, direction: Direction) -> anyhow::Result<()> {
    sqlx::raw_sql(LEDGER_DDL).execute(pool).await?;
    match direction {
        Direction::Status => {
            for migration in MIGRATIONS {
                let state = match stored_checksum(pool, migration.version).await? {
                    Some(stored) if checksum_status(&stored, &checksum(migration.up)) => "applied",
                    Some(_) => "DRIFT",
                    None => "pending",
                };
                println!("{}  {}", migration.version, state);
            }
            // Report-only: missing critical columns never alter the schema here.
            for (table, expected) in CRITICAL_COLUMNS {
                let missing = missing_columns(expected, &actual_columns(pool, table).await?);
                if !missing.is_empty() {
                    println!("MISSING_COLUMNS {table} {}", missing.join(","));
                }
            }
        }
        Direction::Up => {
            // Drift check for every applied migration before any Up SQL runs.
            for migration in MIGRATIONS {
                if let Some(stored) = stored_checksum(pool, migration.version).await? {
                    let current = checksum(migration.up);
                    if !checksum_status(&stored, &current) {
                        anyhow::bail!(
                            "migration {} checksum drift: stored {stored} != current {current}",
                            migration.version
                        );
                    }
                }
            }
            for migration in MIGRATIONS {
                if applied(pool, migration.version).await? {
                    continue;
                }
                sqlx::raw_sql(migration.up).execute(pool).await?;
                sqlx::query(
                    "INSERT INTO v2_rust_migrations (version, checksum, applied_at) VALUES (?, ?, ?) \
                     ON DUPLICATE KEY UPDATE checksum = VALUES(checksum)",
                )
                .bind(migration.version)
                .bind(checksum(migration.up))
                .bind(crate::util::now())
                .execute(pool)
                .await?;
                println!("applied {}", migration.version);
            }
        }
        Direction::Down => {
            for migration in MIGRATIONS.iter().rev() {
                if !applied(pool, migration.version).await? {
                    continue;
                }
                if migration.down.trim().is_empty() {
                    anyhow::bail!("migration {} has no rollback SQL", migration.version);
                }
                sqlx::raw_sql(migration.down).execute(pool).await?;
                sqlx::query("DELETE FROM v2_rust_migrations WHERE version = ?")
                    .bind(migration.version)
                    .execute(pool)
                    .await?;
                println!("rolled back {}", migration.version);
            }
        }
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn migrations_are_ordered_and_have_down_sql() {
        let versions: Vec<&str> = MIGRATIONS.iter().map(|m| m.version).collect();
        let mut sorted = versions.clone();
        sorted.sort();
        assert_eq!(versions, sorted);
        for migration in MIGRATIONS {
            assert!(!migration.up.trim().is_empty());
            assert!(!migration.down.trim().is_empty());
            assert!(migration.down.to_ascii_lowercase().contains("drop table"));
        }
    }

    #[test]
    fn schema_is_idempotent() {
        assert_eq!(
            MIGRATIONS[0]
                .up
                .matches("CREATE TABLE IF NOT EXISTS")
                .count(),
            MIGRATIONS[0].up.matches("CREATE TABLE").count()
        );
    }

    #[test]
    fn checksum_status_detects_drift() {
        let current = checksum(MIGRATIONS[0].up);
        assert!(checksum_status(&current, &current));
        assert!(!checksum_status("deadbeef", &current));
        assert!(!checksum_status(&current, "deadbeef"));
        assert!(!checksum_status("", &current));
    }

    #[test]
    fn missing_columns_detects_missing_in_expected_order() {
        let actual: Vec<String> = ["email", "ID", "token"]
            .iter()
            .map(|s| s.to_string())
            .collect();
        assert_eq!(
            missing_columns(&["id", "email", "password", "token", "uuid"], &actual),
            vec!["password", "uuid"]
        );
        assert!(missing_columns(&["id", "email"], &actual).is_empty());
        assert_eq!(missing_columns(&["id", "email"], &[]), vec!["id", "email"]);
        assert!(missing_columns(&[], &actual).is_empty());
    }

    #[test]
    fn critical_columns_exist_in_schema() {
        let sql = MIGRATIONS[0].up;
        for (table, cols) in CRITICAL_COLUMNS {
            let start = sql
                .find(&format!("CREATE TABLE IF NOT EXISTS `{table}`"))
                .unwrap_or_else(|| panic!("{table} not in schema"));
            let block = &sql[start..];
            let block = &block[..block.find(") ENGINE").expect("table block end")];
            for col in *cols {
                assert!(
                    block.contains(&format!("`{col}`")),
                    "{table}.{col} not in schema"
                );
            }
        }
    }

    #[test]
    fn parses_direction() {
        assert_eq!("up".parse::<Direction>().unwrap(), Direction::Up);
        assert_eq!("down".parse::<Direction>().unwrap(), Direction::Down);
        assert_eq!("status".parse::<Direction>().unwrap(), Direction::Status);
        assert!("sideways".parse::<Direction>().is_err());
    }

    /// Live-DB integration test: skipped (passes trivially) when
    /// `FBOARD_TEST_DATABASE_URL` is unset/empty — e.g. local dev without
    /// MySQL. CI (rust.yml) provisions MariaDB and sets the variable, so
    /// this then really runs: `run(Up)` twice must be idempotent, the
    /// ledger must hold no DRIFT, and every table in the schema must exist.
    #[tokio::test]
    async fn live_migrate_is_idempotent() {
        let Ok(url) = std::env::var("FBOARD_TEST_DATABASE_URL") else {
            return;
        };
        let url = url.trim();
        if url.is_empty() {
            return;
        }
        let pool = connect(url).await.expect("connect test database");

        run(&pool, Direction::Up).await.expect("first migrate up");
        run(&pool, Direction::Up)
            .await
            .expect("second migrate up must be idempotent");

        // Ledger: every version applied with a checksum matching current SQL.
        for migration in MIGRATIONS {
            let stored = stored_checksum(&pool, migration.version)
                .await
                .expect("read ledger checksum")
                .unwrap_or_else(|| panic!("{} missing from ledger", migration.version));
            assert!(
                checksum_status(&stored, &checksum(migration.up)),
                "DRIFT: {} stored {stored} != current {}",
                migration.version,
                checksum(migration.up)
            );
        }

        // Every table declared in the migration SQL must exist afterwards.
        // (actual_columns is empty for a missing table; real tables always
        // have columns.) Covers v2_user / v2_order / v2_server_machine etc.
        let mut tables = Vec::new();
        for migration in MIGRATIONS {
            let mut rest = migration.up;
            while let Some(pos) = rest.find("CREATE TABLE IF NOT EXISTS `") {
                let after = &rest[pos + "CREATE TABLE IF NOT EXISTS `".len()..];
                let end = after.find('`').expect("closing backtick");
                tables.push(after[..end].to_string());
                rest = &after[end..];
            }
        }
        assert!(!tables.is_empty(), "no tables parsed from schema");
        for table in &tables {
            let cols = actual_columns(&pool, table)
                .await
                .unwrap_or_else(|e| panic!("list columns of {table}: {e}"));
            assert!(!cols.is_empty(), "table {table} missing after migrate up");
        }

        // Critical columns on the key tables must all be present.
        for (table, expected) in CRITICAL_COLUMNS {
            let actual = actual_columns(&pool, table)
                .await
                .unwrap_or_else(|e| panic!("list columns of {table}: {e}"));
            let missing = missing_columns(expected, &actual);
            assert!(
                missing.is_empty(),
                "{table} missing critical columns: {}",
                missing.join(",")
            );
        }

        pool.close().await;
    }
}
