<?php

declare(strict_types=1);

namespace Modules\Admin;

use Core\HttpException;
use Core\Response;
use Modules\Feedback\Keys;
use Modules\Feedback\Store as FeedbackStore;

/** Feedback sent through POST /api/feedback. Owner only: it can hold email addresses, screenshots and logs. */
final class FeedbackController
{
    public function index(): Response
    {
        Guard::require('owner');

        $filter = [
            'product' => $this->param('product', 100),
            'status' => $this->param('status', 10),
            'q' => $this->param('q', 100),
            'unread' => ($_GET['unread'] ?? '') === '1',
        ];
        $store = new FeedbackStore();

        return AuthController::page('feedback', 'Feedback', [
            'items' => $store->list($filter, 200),
            'matches' => $store->count($filter),
            'total' => $store->count(),
            'unread' => $store->unreadCount(),
            'products' => $store->products(),
            'filter' => $filter,
            'done' => $this->param('done', 20),
        ]);
    }

    public function show(array $params): Response
    {
        Guard::require('owner');

        $store = new FeedbackStore();
        $item = $store->find((int) ($params['id'] ?? 0)) ?? throw new HttpException(404);
        $store->markRead((int) $item['id']);

        return AuthController::page('feedback-show', 'Feedback #' . $item['id'], [
            'item' => $item,
            'attachments' => $store->attachments((int) $item['id']),
            'done' => $this->param('done', 20),
        ]);
    }

    public function update(array $params): Response
    {
        $admin = Guard::require('owner');
        $store = new FeedbackStore();
        $item = $store->find((int) ($params['id'] ?? 0)) ?? throw new HttpException(404);

        $store->update((int) $item['id'], (string) ($_POST['status'] ?? 'new'), trim((string) ($_POST['notes'] ?? '')));
        Audit::record('feedback.updated', (int) $admin['admin_id'], (string) $admin['username'], 'feedback #' . $item['id']);

        return Response::redirect('/admin/feedback/' . (int) $item['id'] . '?done=saved');
    }

    public function unread(array $params): Response
    {
        $admin = Guard::require('owner');
        $store = new FeedbackStore();
        $item = $store->find((int) ($params['id'] ?? 0)) ?? throw new HttpException(404);

        $store->markUnread((int) $item['id']);
        Audit::record('feedback.unread', (int) $admin['admin_id'], (string) $admin['username'], 'feedback #' . $item['id']);

        return Response::redirect('/admin/feedback?done=unread');
    }

    public function markAllRead(): Response
    {
        $admin = Guard::require('owner');
        (new FeedbackStore())->markAllRead();
        Audit::record('feedback.all-read', (int) $admin['admin_id'], (string) $admin['username'], 'all feedback');

        return Response::redirect('/admin/feedback?done=allread');
    }

    public function delete(array $params): Response
    {
        $admin = Guard::require('owner');
        $store = new FeedbackStore();
        $item = $store->find((int) ($params['id'] ?? 0)) ?? throw new HttpException(404);

        foreach ($store->delete((int) $item['id']) as $name) {
            if (preg_match('/^[a-f0-9]{32}\.[a-z]{3,4}$/', $name)) {
                @unlink(STORAGE_ROOT . '/uploads/feedback/' . $name);
            }
        }
        Audit::record('feedback.deleted', (int) $admin['admin_id'], (string) $admin['username'], 'feedback #' . $item['id']);

        return Response::redirect('/admin/feedback?done=deleted');
    }

    /** An attachment, shown inline. Screenshots are images; logs are served as plain text. */
    public function attachment(array $params): Response
    {
        Guard::require('owner');

        $row = (new FeedbackStore())->attachment((int) ($params['id'] ?? 0)) ?? throw new HttpException(404);
        $path = STORAGE_ROOT . '/uploads/feedback/' . basename((string) $row['stored_name']);
        if (!is_file($path)) {
            throw new HttpException(404);
        }

        $mime = $row['kind'] === 'screenshot' ? (string) $row['mime'] : 'text/plain; charset=UTF-8';

        return Response::file($path, $mime, ['Cache-Control' => 'private, no-store', 'Content-Security-Policy' => "default-src 'none'; img-src 'self'; sandbox"]);
    }

    public function keys(): Response
    {
        Guard::require('owner');

        return $this->keysPage(null, '', $this->param('done', 20));
    }

    /** Creates a key and shows it once, on this response only. */
    public function createKey(): Response
    {
        $admin = Guard::require('owner');

        $label = mb_substr(trim((string) ($_POST['label'] ?? '')), 0, 100);
        $product = mb_substr(trim((string) ($_POST['product'] ?? '')), 0, 100);
        if ($label === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._+\-]*$/', $product)) {
            $response = $this->keysPage(null, 'Give the key a label and a product name (letters, digits, spaces, . _ + -).', '');
            $response->status = 422;

            return $response;
        }

        $keys = new Keys((new FeedbackStore())->db());
        $created = $keys->create($label, $product);
        Audit::record('feedback.key-created', (int) $admin['admin_id'], (string) $admin['username'], 'key #' . $created['id'] . ' for ' . $product);

        return $this->keysPage($created['key'], '', '');
    }

    public function revokeKey(array $params): Response
    {
        $admin = Guard::require('owner');
        $keys = new Keys((new FeedbackStore())->db());
        $key = $keys->find((int) ($params['id'] ?? 0)) ?? throw new HttpException(404);

        $keys->revoke((int) $key['id']);
        Audit::record('feedback.key-revoked', (int) $admin['admin_id'], (string) $admin['username'], 'key #' . $key['id'] . ' for ' . $key['product']);

        return Response::redirect('/admin/feedback/keys?done=revoked');
    }

    private function keysPage(?string $newKey, string $error, string $done): Response
    {
        return AuthController::page('feedback-keys', 'Feedback keys', [
            'keys' => (new Keys((new FeedbackStore())->db()))->all(),
            'newKey' => $newKey,
            'error' => $error,
            'done' => $done,
        ]);
    }

    private function param(string $key, int $max): string
    {
        return is_string($_GET[$key] ?? null) ? mb_substr(trim($_GET[$key]), 0, $max) : '';
    }
}
