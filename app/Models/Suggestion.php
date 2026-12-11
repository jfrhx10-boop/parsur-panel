<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Suggestion extends Model
{
    protected $fillable = ['user_id', 'section', 'url', 'body', 'status', 'reply', 'gh_issue', 'gh_comments', 'replied_at'];

    protected $casts = ['replied_at' => 'datetime'];

    public const STATUS = [
        'nueva' => ['Enviada', ''],
        'en_curso' => ['En marcha', 'warn'],
        'pregunta' => ['Claude pregunta', 'warn'],
        'hecha' => ['Hecha', 'b-instock'],
        'descartada' => ['Descartada', 'b-outofstock'],
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function statusLabel(): string
    {
        return self::STATUS[$this->status][0] ?? $this->status;
    }

    public function statusClass(): string
    {
        return self::STATUS[$this->status][1] ?? '';
    }
}
