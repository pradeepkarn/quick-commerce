<?php

namespace App\Ai\Jobs;

use App\Ai\Exceptions\AiRequestFailed;
use App\Ai\Support\AiBackground;
use App\Ai\Support\AiJobResult;
use App\Blog\Services\BlogDraftWriter;
use App\Models\Admin;
use App\Services\AdminActivityLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes a blog draft with AI off the page request (docs/prompts/blog.md, B3). A long draft can take Gemini more
 * than a page request allows; the AI draft page shows progress and opens the draft when it is ready.
 *
 * Stale jobs never cost an AI request: if the page has stopped waiting, or the job starts too late for its answer
 * to arrive before the page gives up, it ends without calling the provider.
 */
class WriteBlogDraftJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Never repeated: a second try would be a second paid AI request */
    public int $tries = 1;

    public int $timeout;

    public int $queuedAt;

    public function __construct(
        public string $token,
        public int $adminId,
        public string $subject,
        public int $subjectId,
        public string $length,
        public string $notes,
        public bool $background = true,
    ) {
        $this->timeout = AiBackground::providerTimeout() + 30;
        $this->queuedAt = now()->getTimestamp();
    }

    public function handle(BlogDraftWriter $writer): void
    {
        if (! AiJobResult::isWaiting($this->token)) {
            return;
        }

        if ($this->background && AiBackground::startedTooLate($this->queuedAt)) {
            Log::warning('AI blog draft job started too late and was skipped', ['admin_id' => $this->adminId]);
            AiJobResult::fail($this->token, 'AI was busy and could not start in time. Please try again.');

            return;
        }

        $admin = Admin::find($this->adminId);
        if (! $admin) {
            AiJobResult::fail($this->token, 'Your staff account is no longer available.');

            return;
        }

        if ($this->background) {
            config(['ai.timeout' => AiBackground::providerTimeout()]);
            // The writer was built before the longer wait was set; build it again with it
            $writer = app(BlogDraftWriter::class);
        }

        try {
            $post = $writer->write($admin, $this->subject, $this->subjectId, $this->length, $this->notes);
        } catch (AiRequestFailed $e) {
            AiJobResult::fail($this->token, $e->getMessage());

            return;
        }

        AdminActivityLogger::log('blog.ai_draft', $post, ['subject' => $this->subject, 'subject_id' => $this->subjectId, 'title' => $post->title], $admin);
        AiJobResult::succeed($this->token, ['post_id' => $post->id]);
    }

    public function failed(?Throwable $e): void
    {
        AiJobResult::fail($this->token, 'AI could not finish this draft. Please try again.');
    }
}
