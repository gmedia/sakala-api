<?php

declare(strict_types=1);

use App\Actions\Deployment\TransitionDeploymentAction;
use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the build phase is timed from its start to whatever follows', function (DeploymentStatus $next): void {
    $this->freezeSecond();
    $deployment = Deployment::factory()->create(['status' => DeploymentStatus::Cloning]);
    $transition = app(TransitionDeploymentAction::class);
    $startedAt = now()->toImmutable();

    $transition->handle($deployment, DeploymentStatus::Building);
    expect($deployment->refresh())->build_started_at->equalTo($startedAt)->toBeTrue()->build_finished_at->toBeNull();

    $this->travel(90)->seconds();
    $transition->handle($deployment, $next);
    $this->travel(10)->seconds();

    if (! $next->isTerminal()) {
        $transition->handle($deployment, DeploymentStatus::Succeeded);
    }

    expect($deployment->refresh()->build_finished_at->equalTo($startedAt->addSeconds(90)))->toBeTrue();
})->with([DeploymentStatus::Deploying, DeploymentStatus::Failed, DeploymentStatus::Cancelled]);

test('a deployment that never builds has no build time', function (): void {
    $deployment = Deployment::factory()->create(['status' => DeploymentStatus::Cloning]);

    app(TransitionDeploymentAction::class)->handle($deployment, DeploymentStatus::Deploying);

    expect($deployment->refresh())->build_started_at->toBeNull()->build_finished_at->toBeNull();
});
