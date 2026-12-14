<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Outbound media used to keep its caption only in content.caption, while inbound
     * media has always had it in text_body. Old rows are brought in line.
     */
    public function up(): void
    {
        DB::table('whatsapp_messages')
            ->where('direction', 'outbound')
            ->whereIn('type', ['image', 'video', 'document'])
            ->whereNull('text_body')
            ->select(['id', 'content'])
            // Read in PHP: JSON operators differ per database
            ->chunkById(500, function ($messages) {
                foreach ($messages as $message) {
                    $caption = json_decode((string) $message->content, true)['caption'] ?? null;

                    if (is_string($caption) && $caption !== '') {
                        DB::table('whatsapp_messages')->where('id', $message->id)->update(['text_body' => $caption]);
                    }
                }
            });
    }

    /**
     * Not undone: afterwards a backfilled row cannot be told from a new one.
     */
    public function down(): void {}
};
