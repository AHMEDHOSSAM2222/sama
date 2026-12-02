<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\Notifier;

/** The bell: messages inside the system about requests. */
final class NotificationController
{
    public function index(): void
    {
        $user = Auth::requireLogin();
        view('notifications/index', [
            'title' => __('Notifications'),
            'items' => Notifier::latest((int) $user['id'], 200),
        ]);
    }

    /** Marks the notification read and opens its page. */
    public function open(string $id): void
    {
        $user = Auth::requireLogin();
        $n = DB::one('SELECT * FROM notifications WHERE id = ? AND user_id = ?', [(int) $id, $user['id']]);
        if (!$n) {
            redirect('/notifications');
        }
        if ($n['read_at'] === null) {
            DB::update('notifications', ['read_at' => now()], 'id = ?', [$n['id']]);
        }
        redirect(str_starts_with($n['url'], '/') ? $n['url'] : '/notifications');
    }

    public function readAll(): void
    {
        $user = Auth::requireLogin();
        DB::run('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL', [now(), $user['id']]);
        back('/notifications');
    }

    /** JSON for the bell (checked every 30 seconds). */
    public function poll(): void
    {
        $user = Auth::requireLogin();
        json_response([
            'unread' => Notifier::unreadCount((int) $user['id']),
            'items' => array_map(static fn ($n) => [
                'id' => (int) $n['id'],
                'title' => $n['title'],
                'body' => $n['body'],
                'ago' => $n['ago'],
                'unread' => $n['read_at'] === null,
                'url' => url('/notifications/' . $n['id']),
            ], Notifier::latest((int) $user['id'], 8)),
        ]);
    }
}
