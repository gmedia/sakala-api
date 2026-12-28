<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportSource;
use App\Enums\AbuseReportStatus;
use App\Models\AbuseReport;
use App\Models\Project;
use App\Support\Abuse\AbuseReference;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AbuseReport> */
class AbuseReportFactory extends Factory
{
    public function definition(): array
    {
        return [
            'reference' => AbuseReference::generate(),
            'source' => AbuseReportSource::PublicForm,
            'category' => AbuseReportCategory::Phishing,
            'status' => AbuseReportStatus::New,
            'target_url' => 'https://contoh.example/masuk',
            'target_host' => 'contoh.example',
            'description' => 'Halaman ini meniru situs bank.',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ];
    }

    /** Matched to the project, as a report about its Sakala address is. */
    public function about(Project $project): self
    {
        $host = $project->slug.'.'.config()->string('sakala.project.default_domain');

        return $this->state([
            'project_id' => $project->id,
            'workspace_id' => $project->workspace_id,
            'target_url' => "https://{$host}/",
            'target_host' => $host,
        ]);
    }

    public function from(string $name, string $email): self
    {
        return $this->state(['reporter_name' => $name, 'reporter_email' => $email]);
    }

    public function closed(AbuseReportStatus $status = AbuseReportStatus::Actioned): self
    {
        return $this->state(['status' => $status, 'resolved_at' => now()]);
    }
}
