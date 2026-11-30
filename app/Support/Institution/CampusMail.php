<?php

declare(strict_types=1);

namespace App\Support\Institution;

use App\Models\User;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Lifecycle email of campus verification (ADR-025): reminders, grace, and
 * the end. Sent after the transaction commits, only while email can reach
 * people, and a delivery problem is reported, never raised, like the
 * suspension notice: the state change has already happened. The code email
 * is not sent through here: its endpoint answers 503 while email is off.
 */
final class CampusMail
{
    public static function toUser(User $user, Notification $notification): void
    {
        self::send($user, $notification);
    }

    public static function toAddress(string $address, Notification $notification): void
    {
        self::send((new AnonymousNotifiable)->route('mail', $address), $notification);
    }

    private static function send(User|AnonymousNotifiable $notifiable, Notification $notification): void
    {
        if (! config('sakala.email_delivery_enabled')) {
            return;
        }

        DB::afterCommit(static function () use ($notifiable, $notification): void {
            try {
                $notifiable->notify($notification);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
