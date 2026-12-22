<?php

namespace App\Outbox;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every message the system sends goes through here: it is written to
 * outbox_messages first (so there is one log of what was sent, to whom and
 * whether it worked), then delivered. Delivery is retried by the background
 * task `outbox.deliver` until it succeeds or MAX_ATTEMPTS is reached.
 *
 * Email goes through Laravel's mailer (MAIL_MAILER: smtp for Brevo, or log in
 * development). WhatsApp is not sent automatically yet: see the roadmap, F5.
 */
final class Outbox
{
    public const MAX_ATTEMPTS = 5;

    /**
     * Queues an email and tries to deliver it straight away, or, inside a
     * database transaction, once it commits (so a rolled-back change sends nothing).
     *
     * @param  array{heading?: string, lines: list<string>, action?: array{label: string, url: string}, footer?: string}  $content
     */
    public function email(string $to, string $template, string $subject, array $content, ?string $tenantId = null): string
    {
        $id = (string) Str::uuid7();
        DB::table('outbox_messages')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'channel' => 'email', 'recipient' => mb_substr(strtolower(trim($to)), 0, 200),
            'template' => $template, 'subject' => mb_substr($subject, 0, 200), 'payload' => json_encode($content),
            'status' => 'pending', 'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::afterCommit(fn () => $this->deliver($id));

        return $id;
    }

    /** Delivers messages still pending (oldest first); returns how many were sent. */
    public function deliverPending(int $limit = 50): int
    {
        $sent = 0;
        foreach (DB::table('outbox_messages')->where('status', 'pending')->orderBy('created_at')->limit($limit)->pluck('id') as $id) {
            $sent += $this->deliver($id) ? 1 : 0;
        }

        return $sent;
    }

    public function deliver(string $id): bool
    {
        $row = DB::table('outbox_messages')->where('id', $id)->where('status', 'pending')->first();
        if (! $row) {
            return false;
        }
        try {
            if ($row->channel !== 'email') {
                throw new \RuntimeException("No automatic delivery for {$row->channel} messages yet.");
            }
            Mail::to($row->recipient)->send(new OutboxMail($row->subject, json_decode($row->payload, true)));
            DB::table('outbox_messages')->where('id', $id)->update(['status' => 'sent', 'attempts' => $row->attempts + 1, 'sent_at' => now(), 'last_error' => null, 'updated_at' => now()]);

            return true;
        } catch (Throwable $e) {
            $attempts = $row->attempts + 1;
            DB::table('outbox_messages')->where('id', $id)->update([
                'status' => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending', 'attempts' => $attempts,
                'last_error' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now(),
            ]);
            report($e);

            return false;
        }
    }
}
