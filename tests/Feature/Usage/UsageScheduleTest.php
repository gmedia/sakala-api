<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

test('usage commands run on one server, and a mutex left behind costs at most half an hour', function (string $command, string $expression, int $expiresAt): void {
    $event = collect(app(Schedule::class)->events())->first(static fn ($event): bool => str_ends_with((string) $event->command, $command));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe($expression)
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe($expiresAt);
})->with([
    ['usage:snapshot-storage', '5 * * * *', 30],
    ['usage:meter', '30 * * * *', 30],
    ['usage:prune', '0 0 * * *', 1440],
]);
