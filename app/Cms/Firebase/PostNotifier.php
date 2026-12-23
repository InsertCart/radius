<?php

namespace App\Cms\Firebase;

use App\Models\Post;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tells push subscribers about a new post, once.
 *
 * It hangs off the Post model rather than any one controller, so a post
 * published from the admin panel, over MCP, or by a plugin is announced the
 * same way. Posts scheduled for later are picked up by the scheduler.
 *
 * posts.notified_at records that a post has been dealt with. It is stamped the
 * moment a post goes live even when nothing is sent, so switching the feature
 * on later never announces the back catalogue.
 */
class PostNotifier
{
    /** A post dated further back than this is archive material, not news. */
    private const FRESH_HOURS = 24;

    public function __construct(private FirebaseManager $firebase) {}

    public function isEnabled(): bool
    {
        return $this->firebase->isEnabled()
            && modules()->enabled('blog')
            && settings()->bool('firebase_notify_posts');
    }

    /** Called on every save of a post. */
    public function postSaved(Post $post): void
    {
        if ($post->notified_at !== null || ! $this->isLive($post)) {
            return;
        }

        // After the commit, so a rolled-back save announces nothing. After the
        // response, so the author is not left waiting on every device.
        DB::afterCommit(function () use ($post) {
            if ($this->claim($post)) {
                defer(fn () => $this->announce($post), always: true);
            }
        });
    }

    /** Announce scheduled posts whose time has come. Returns how many. */
    public function sendDue(): int
    {
        return Post::published()
            ->whereNull('notified_at')
            ->orderBy('published_at')
            ->limit(100)
            ->get()
            ->filter(fn (Post $post) => $this->claim($post))
            ->each(fn (Post $post) => $this->announce($post))
            ->count();
    }

    /**
     * Mark the post as dealt with, and say whether it should be announced.
     *
     * One conditional UPDATE, so two saves at once - or a save racing the
     * scheduler - cannot both send.
     */
    private function claim(Post $post): bool
    {
        $claimed = Post::whereKey($post->getKey())
            ->whereNull('notified_at')
            ->toBase()
            ->update(['notified_at' => now()]);

        return $claimed === 1
            && $this->isEnabled()
            && ($post->published_at === null || $post->published_at->gt(now()->subHours(self::FRESH_HOURS)));
    }

    private function announce(Post $post): void
    {
        ignore_user_abort(true);
        @set_time_limit(0);

        $url = $post->url();
        $image = $post->imageUrl();

        $result = $this->firebase->broadcast(
            $this->plain($post->title, 120),
            $this->plain($post->summary(), 160),
            ['type' => 'post', 'post_id' => $post->getKey(), 'slug' => $post->slug],
            $url,
            Str::startsWith((string) $image, 'https://') ? $image : null,
        );

        if ($result['sent'] + $result['failed'] > 0) {
            activity('push.post', "Notified {$result['sent']} device(s) about \"{$post->title}\"; {$result['failed']} failed.", $post, $result);
        }
    }

    private function isLive(Post $post): bool
    {
        return $post->status === 'published' && ! $post->published_at?->isFuture();
    }

    /** Notifications show text as typed, so markup and entities come out. */
    private function plain(?string $text, int $limit): string
    {
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return Str::limit(Str::squish($text), $limit);
    }
}
