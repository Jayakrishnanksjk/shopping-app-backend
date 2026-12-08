<?php

namespace App\Services;

use App\Models\DeviceToken;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;

class FcmService
{
    public const ALL_USERS_TOPIC = 'all_users';

    protected ?Messaging $messaging = null;
    protected bool $bootFailed = false;
    protected string $bootError = '';

    protected function messaging(): ?Messaging
    {
        if ($this->messaging || $this->bootFailed) {
            return $this->messaging;
        }
        try {
            if (!interface_exists(\Kreait\Firebase\Contract\Messaging::class) && !class_exists(\Kreait\Firebase\Contract\Messaging::class)) {
                $this->bootFailed = true;
                $this->bootError = 'kreait/firebase-php not installed';
                return null;
            }
            $factory = (new \Kreait\Firebase\Factory);
            $credentials = config('services.firebase.credentials');
            $projectId = config('services.firebase.project_id');
            // Resolve relative paths against the app root so CWD can never matter
            // (web server, cron, queue workers and Octane all boot with different CWDs).
            if (is_string($credentials) && $credentials !== '' && !is_file($credentials)) {
                $candidate = base_path($credentials);
                if (is_file($candidate)) {
                    $credentials = $candidate;
                }
            }
            if ($credentials && is_file($credentials)) {
                $factory = $factory->withServiceAccount($credentials);
            } elseif ($credentials) {
                $this->bootFailed = true;
                $this->bootError = 'Firebase key file not found: ' . config('services.firebase.credentials');
                Log::warning('FCM key missing: ' . $this->bootError);
                return null;
            }
            if ($projectId) {
                $factory = $factory->withProjectId($projectId);
            }
            $this->messaging = $factory->createMessaging();
        } catch (\Throwable $e) {
            $this->bootFailed = true;
            $this->bootError = $e->getMessage();
            Log::warning('FCM boot failed: ' . $e->getMessage());
        }
        return $this->messaging;
    }

    public function isConfigured(): bool
    {
        return $this->messaging() !== null;
    }

    public function bootError(): string
    {
        $this->messaging();
        return $this->bootError;
    }

    protected function buildMessage(string $title, string $body, ?string $imageUrl, array $data): CloudMessage
    {
        $notification = Notification::create($title, $body, $imageUrl ?: null);
        $message = CloudMessage::new()->withNotification($notification)->withData($data);
        // High priority + default channel for Android; full APNs alert payload + headers for iOS.
        $apns = [
            'headers' => [
                'apns-push-type' => 'alert',
                'apns-priority' => '10',
            ],
            'payload' => [
                'aps' => [
                    'alert' => [
                        'title' => $title,
                        'body' => $body,
                    ],
                    'sound' => 'default',
                    'badge' => 1,
                    'content-available' => 1,
                    'mutable-content' => 1,
                ],
            ],
        ];
        if ($imageUrl) {
            $apns['fcm_options'] = ['image' => $imageUrl];
        }
        $message = $message->withAndroidConfig([
            'priority' => 'high',
            'notification' => array_filter([
                'channel_id' => 'default',
                'image' => $imageUrl,
            ]),
        ])->withApnsConfig($apns);
        return $message;
    }

    /** Push to the shared topic. Reaches logged-out guests too (app subscribes on launch). */
    public function sendToTopic(string $topic, string $title, string $body, ?string $imageUrl = null, array $data = []): array
    {
        $data = $this->stringifyData($data);
        if (!$this->messaging()) {
            Log::info('[FCM:log-mode] topic=' . $topic . ' title=' . $title . ' body=' . $body);
            return ['success' => 0, 'failure' => 0, 'mode' => 'log', 'reason' => $this->bootError];
        }
        try {
            $message = $this->buildMessage($title, $body, $imageUrl, $data)->withChangedTarget('topic', $topic);
            $this->messaging()->send($message);
            return ['success' => 1, 'failure' => 0, 'mode' => 'fcm'];
        } catch (\Throwable $e) {
            Log::error('FCM topic send failed: ' . $e->getMessage());
            return ['success' => 0, 'failure' => 1, 'mode' => 'fcm', 'reason' => $e->getMessage()];
        }
    }

    /**
     * Deliver to stored device tokens with one FCM send per token.
     * (FCM's /batch multicast endpoint is unreliable — individual sends use the
     * same proven path as topic delivery.) Invalid tokens are deactivated.
     * Note: at large scale move sending to a queue worker (see SendPushBroadcastJob).
     */
    public function sendToTokens(array $tokens, string $title, string $body, ?string $imageUrl = null, array $data = []): array
    {
        $data = $this->stringifyData($data);
        $tokens = array_values(array_unique(array_filter($tokens)));
        if (empty($tokens)) {
            return ['success' => 0, 'failure' => 0, 'mode' => $this->isConfigured() ? 'fcm' : 'log'];
        }
        if (!$this->messaging()) {
            Log::info('[FCM:log-mode] tokens=' . count($tokens) . ' title=' . $title);
            return ['success' => 0, 'failure' => 0, 'mode' => 'log', 'reason' => $this->bootError];
        }
        $success = 0;
        $failure = 0;
        $firstError = null;
        foreach ($tokens as $token) {
            try {
                $message = $this->buildMessage($title, $body, $imageUrl, $data)->withChangedTarget('token', $token);
                $this->messaging()->send($message);
                $success++;
            } catch (\Throwable $e) {
                $failure++;
                $firstError ??= substr($e->getMessage(), 0, 200);
                if ($this->isDeadToken($e)) {
                    DeviceToken::where('token', $token)->update(['is_active' => false]);
                } else {
                    Log::warning('FCM token send failed: ' . $e->getMessage());
                }
            }
        }
        return ['success' => $success, 'failure' => $failure, 'mode' => 'fcm', 'first_error' => $firstError];
    }

    protected function isDeadToken(\Throwable $e): bool
    {
        if ($e instanceof \Kreait\Firebase\Exception\Messaging\NotFound) {
            return true;
        }
        $reason = strtolower($e->getMessage());
        foreach (['not-registered', 'unregistered', 'invalid-registration', 'invalid-argument', 'requested entity was not found'] as $needle) {
            if (str_contains($reason, $needle)) {
                return true;
            }
        }
        return false;
    }

    protected function stringifyData(array $data): array
    {
        // FCM data values must be strings.
        return collect($data)->map(fn ($v) => is_string($v) ? $v : (string) json_encode($v))->toArray();
    }
}
