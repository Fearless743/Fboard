<?php

namespace App\Models;

use App\Traits\HasPinyinSearch;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\SerializesAttributesFast;

class Knowledge extends Model
{
    use SerializesAttributesFast;
    use HasPinyinSearch;

    protected $table = 'v2_knowledge';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'show' => 'boolean',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    /**
     * 需要生成拼音索引的字段
     */
    protected array $pinyinSearchable = ['title', 'category'];
}
