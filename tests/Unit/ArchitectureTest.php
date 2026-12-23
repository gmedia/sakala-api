<?php

declare(strict_types=1);

use App\Events\QueuedBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\File;

arch('the API application remains independent from frontend and starter-kit frameworks')
    ->expect('App')
    ->not->toUse([
        'Inertia',
        'Laravel\\Fortify',
    ]);

arch('actions remain independent from the HTTP transport layer')
    ->expect('App\\Actions')
    ->not->toUse('App\\Http');

arch('API resources use the Laravel resource boundary')
    ->expect('App\\Http\\Resources')
    ->toExtend(JsonResource::class);

arch('API controllers do not validate requests inline')
    ->expect('App\\Http\\Controllers\\Api')
    ->not->toUse('Illuminate\\Support\\Facades\\Validator');

test('every broadcast event retries and expires like the others', function (): void {
    $broadcasts = [];

    foreach (File::allFiles(app_path()) as $file) {
        $class = 'App\\'.strtr(substr($file->getRelativePathname(), 0, -4), '/', '\\');

        if (is_subclass_of($class, ShouldBroadcast::class) && ! (new ReflectionClass($class))->isAbstract()) {
            $broadcasts[] = $class;
        }
    }

    expect($broadcasts)->not->toBeEmpty()->each->toExtend(QueuedBroadcast::class);
});
