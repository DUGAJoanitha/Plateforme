<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AIConversation extends Model
{
    use HasFactory;

    protected $table = 'ai_conversations';

    protected $fillable = [
        'user_id',
        'context_type',
        'context_id',
        'messages',
    ];

    protected $casts = [
        'messages' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function appendExchange(?string $question, string $response): void
    {
        $messages = $this->messages ?? [];

        if ($question) {
            $messages[] = ['role' => 'user', 'content' => $question, 'at' => now()->toISOString()];
        }

        $messages[] = ['role' => 'assistant', 'content' => $response, 'at' => now()->toISOString()];

        $this->messages = $messages;
        $this->save();
    }
}
