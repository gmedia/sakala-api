<?php

declare(strict_types=1);

use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomStaffRole;
use App\Enums\WorkspaceRole;
use App\Exceptions\Classroom\ClassroomFullException;
use App\Models\AuditEvent;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\LimitProfile;
use App\Models\User;
use App\Notifications\Classroom\ClassroomInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

// CSV rosters and class invitations by email (ADR-026, slice A2).

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Notification::fake();

    $this->teacher = User::factory()->create(['name' => 'Bu Rani']);
    $this->host = learnHost($this->teacher, ['max_classroom_participants' => 10]);
    $this->classroom = learnClassroom($this->teacher, $this->host, ['asks_student_number' => true]);
});

function rosterPreview(object $test, string $csv, ?User $as = null): TestResponse
{
    return $test->actingAs($as ?? $test->teacher, 'web')
        ->post("/api/v1/app/classrooms/{$test->classroom->id}/roster/preview", ['file' => rosterUpload($csv)], ['Accept' => 'application/json']);
}

function rosterImport(object $test, string $csv, ?User $as = null): TestResponse
{
    return $test->actingAs($as ?? $test->teacher, 'web')
        ->post("/api/v1/app/classrooms/{$test->classroom->id}/roster/import", ['file' => rosterUpload($csv)], ['Accept' => 'application/json']);
}

/** @return array<int, array{line: int, status: string, issues: list<string>}> line => row */
function rosterRows(TestResponse $response): array
{
    return collect($response->json('data.rows'))->keyBy('line')->all();
}

test('the roster endpoints answer 404 while the flag is off', function (): void {
    config(['sakala.learn.enabled' => false]);
    $csv = "nama,email\nAni,ani@example.test\n";

    rosterPreview($this, $csv)->assertNotFound()->assertJsonMissingPath('code');
    rosterImport($this, $csv)->assertNotFound()->assertJsonMissingPath('code');

    expect(ClassroomEnrollment::query()->count())->toBe(0);
    Notification::assertNothingSent();
});

test('a preview reads commas and reports every row without inviting anyone', function (): void {
    $response = rosterPreview($this, "nama,email,nim\nAni Lestari,Ani@Example.test,A11.2026.001\n\"Budi, S.Kom\",budi@example.test,A11.2026.002\n")
        ->assertOk()
        ->assertJsonPath('data.delimiter', ',')
        ->assertJsonPath('data.rows_count', 2)
        ->assertJsonPath('data.ready_count', 2)
        ->assertJsonPath('data.places_left', 10)
        ->assertJsonPath('data.fits', true);

    expect($response->json('data.rows.0'))->toBe([
        'line' => 2,
        'status' => 'ready',
        'issues' => [],
        'name' => 'Ani Lestari',
        'email' => 'ani@example.test',
        'student_number' => 'A11.2026.001',
    ])->and($response->json('data.rows.1.name'))->toBe('Budi, S.Kom')
        ->and(ClassroomEnrollment::query()->count())->toBe(0);

    Notification::assertNothingSent();
});

test('semicolons and a UTF-8 BOM, as Excel with an Indonesian locale saves, are read', function (): void {
    $csv = "\xEF\xBB\xBFNama;E-mail;NPM\r\nSiti Nurhaliza;siti@example.test;123\r\n\r\nDewi Ayu;dewi@example.test;124\r\n";

    $response = rosterPreview($this, $csv)->assertOk()->assertJsonPath('data.delimiter', ';')->assertJsonPath('data.ready_count', 2);

    // The blank line keeps its spreadsheet row number.
    expect(array_keys(rosterRows($response)))->toBe([2, 4])
        ->and($response->json('data.rows.0.name'))->toBe('Siti Nurhaliza');
});

test('a file that is not UTF-8, has no header, has no rows, or has 201 rows is refused whole', function (string $csv, string $reason): void {
    rosterPreview($this, $csv)->assertStatus(422)->assertJsonPath('code', 'CLASSROOM_ROSTER_INVALID')->assertJsonPath('reason', $reason);
    rosterImport($this, $csv)->assertStatus(422)->assertJsonPath('code', 'CLASSROOM_ROSTER_INVALID')->assertJsonPath('reason', $reason);

    expect(ClassroomEnrollment::query()->count())->toBe(0);
})->with([
    'Windows-1252' => ["nama,email\nJos\xE9,jose@example.test\n", 'encoding'],
    'UTF-16' => [mb_convert_encoding("nama,email\nAni,ani@example.test\n", 'UTF-16LE', 'UTF-8'), 'encoding'],
    'no email column' => ["nama,nim\nAni,1\n", 'header'],
    'tab separated' => ["nama\temail\nAni\tani@example.test\n", 'header'],
    'blank first line' => ["\nnama,email\nAni,ani@example.test\n", 'header'],
    'header only' => ["nama,email\n\n,\n", 'empty'],
    '201 rows' => ["nama,email\n".implode('', array_map(fn (int $i): string => "Peserta {$i},p{$i}@example.test\n", range(1, 201))), 'too_many_rows'],
]);

test('campus exports with empty or repeated extra columns, quoted quotes, and quoted separators are read', function (): void {
    // league/csv would refuse such a header as its own column names; the
    // roster maps only the columns it knows, by position.
    $csv = "No,Nama,,Email,Prodi,Prodi,NIM\n1,\"Budi \"\"Bud\"\" Santoso\",,budi@example.test,TI,TI,A.1\n2,\"Citra; S.Kom\",,citra@example.test,SI,SI,A.2\n";

    $rows = rosterRows(rosterPreview($this, $csv)->assertOk()->assertJsonPath('data.delimiter', ',')->assertJsonPath('data.ready_count', 2));

    expect($rows[2]['name'])->toBe('Budi "Bud" Santoso')
        ->and($rows[2]['student_number'])->toBe('A.1')
        ->and($rows[3]['name'])->toBe('Citra; S.Kom');
});

test('a value that starts with the text marker comes back as written', function (): void {
    $rows = rosterRows(rosterPreview($this, "nama,email\n'=1+1,ani@example.test\n")->assertOk());

    expect($rows[2]['name'])->toBe("'=1+1");
});

test('200 rows is the most a file may hold', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 200]);
    $csv = "nama,email\n".implode('', array_map(fn (int $i): string => "Peserta {$i},p{$i}@example.test\n", range(1, 200)));

    rosterPreview($this, $csv)->assertOk()->assertJsonPath('data.ready_count', 200);
});

test('a file over 256 KB is refused by validation', function (): void {
    $csv = "nama,email\n".str_repeat('x', 257 * 1024);

    rosterPreview($this, $csv)->assertStatus(422)->assertJsonValidationErrors('file');
});

test('broken rows say why, and rows sharing an address or a student number in the file are both left out', function (): void {
    $csv = implode("\n", [
        'nama,email,nim',
        'Ani,ani@example.test,001',
        ',tanpa-nama@example.test,002',
        'Budi,bukan-email,003',
        'Citra,,004',
        'Dodi,dodi@example.test,NIM 005!',
        'Eka,eka@example.test,006,lebih',
        str_repeat('N', 121).',panjang@example.test,007',
        'Fajar,dobel@example.test,008',
        'Gita,DOBEL@example.test,009',
        'Hadi,hadi@example.test,010',
        'Indah,indah@example.test,010',
    ])."\n";

    $rows = rosterRows(rosterPreview($this, $csv)->assertOk()
        ->assertJsonPath('data.ready_count', 1)
        ->assertJsonPath('data.invalid_count', 10));

    expect($rows[2]['status'])->toBe('ready')
        ->and($rows[3]['issues'])->toBe(['name_missing'])
        ->and($rows[4]['issues'])->toBe(['email_invalid'])
        ->and($rows[5]['issues'])->toBe(['email_missing'])
        ->and($rows[6]['issues'])->toBe(['student_number_invalid'])
        ->and($rows[7]['issues'])->toBe(['malformed'])
        ->and($rows[8]['issues'])->toBe(['name_too_long'])
        ->and($rows[9]['issues'])->toBe(['duplicate_email'])
        ->and($rows[10]['issues'])->toBe(['duplicate_email'])
        ->and($rows[11]['issues'])->toBe(['duplicate_student_number'])
        ->and($rows[12]['issues'])->toBe(['duplicate_student_number']);

    rosterImport($this, $csv)->assertOk()->assertJsonPath('data.invited_count', 1)->assertJsonPath('data.invalid_count', 10);

    expect(ClassroomEnrollment::query()->pluck('invited_email')->all())->toBe(['ani@example.test']);
});

test('a student number is not checked and not kept when the class does not ask for one', function (): void {
    $this->classroom->update(['asks_student_number' => false]);

    $response = rosterPreview($this, "nama,email,nim\nAni,ani@example.test,NIM 005!\nBudi,budi@example.test,NIM 005!\n")->assertOk();

    expect($response->json('data.ready_count'))->toBe(2)
        ->and($response->json('data.rows.0.student_number'))->toBeNull();

    rosterImport($this, "nama,email,nim\nAni,ani@example.test,001\n")->assertOk();

    expect(ClassroomEnrollment::query()->sole()->student_number)->toBeNull();
});

test('rows already on the roster are skipped, and a student number of someone else is flagged', function (): void {
    // Cita was invited from a CSV and accepted; Ani is still invited.
    $tokens = learnInvite($this->teacher, $this->classroom, "nama,email,nim\nAni,ani@example.test,001\nCita,cita@kampus.example.test,777\n");
    $this->actingAs(User::factory()->create(['email' => 'cita.pribadi@example.test']), 'web')
        ->postJson("/api/v1/app/classroom-invites/{$tokens['cita@kampus.example.test']}/accept")
        ->assertCreated();

    $rows = rosterRows(rosterPreview($this, implode("\n", [
        'nama,email,nim',
        'Ani lagi,ANI@example.test,',
        'Cita,cita@kampus.example.test,777',
        'Orang lain,lain@example.test,001',
        'Baru,baru@example.test,002',
    ])."\n")->assertOk());

    expect($rows[2])->toMatchArray(['status' => 'skipped', 'issues' => ['already_invited']])
        ->and($rows[3])->toMatchArray(['status' => 'skipped', 'issues' => ['already_participant']])
        ->and($rows[4])->toMatchArray(['status' => 'invalid', 'issues' => ['student_number_taken']])
        ->and($rows[5]['status'])->toBe('ready');
});

test('regression: the preview never tells whether an address is the account email of a participant', function (): void {
    // Joined through the link, signing in with joined@example.test, NIM 777.
    $joined = User::factory()->create(['email' => 'Joined@Example.test']);
    $token = learnJoinToken($this->teacher, $this->classroom);
    $this->actingAs($joined, 'web')->postJson("/api/v1/app/classroom-invites/{$token}/accept", ['student_number' => '777'])->assertCreated();

    // Everything but the echoed address itself.
    $preview = fn (string $email, string $number): array => Arr::except(rosterRows(rosterPreview($this, "nama,email,nim\nX,{$email},{$number}\n")->assertOk())[2], ['email']);

    // The account email answers exactly like an address nobody uses.
    expect($preview('joined@example.test', '001'))->toBe($preview('nobody@example.test', '001'))
        ->and($preview('joined@example.test', '001')['status'])->toBe('ready')
        // A student number taken answers the same whatever the address.
        ->and($preview('joined@example.test', '777')['issues'])->toBe(['student_number_taken'])
        ->and($preview('nobody@example.test', '777')['issues'])->toBe(['student_number_taken']);

    // Importing invites the address; the participant accepting it is told they already joined.
    $tokens = learnInvite($this->teacher, $this->classroom, "nama,email,nim\nX,joined@example.test,\n");
    $this->actingAs($joined, 'web')->postJson("/api/v1/app/classroom-invites/{$tokens['joined@example.test']}/accept")
        ->assertStatus(409)
        ->assertJsonPath('code', 'CLASSROOM_ALREADY_JOINED');
});

test('regression: names with control, line break, or bidirectional characters, and addresses without a dotted public domain, are invalid', function (): void {
    $csv = implode("\n", [
        'nama,email',
        "Ani\u{202E}fdp.exe,ani@example.test",
        '"Budi'."\n".'Baris dua",budi@example.test',
        "Citra\tTab,citra@example.test",
        "Dodi\u{2066}isolasi,dodi@example.test",
        'Eka,eka@localhost',
        'Fajar,fajar@[10.0.0.1]',
        'Gita,gita@10.0.0.1',
        'Hadi,hadi@example.',
        'Siti Nurhaliza Ñoño,siti@kampus.example.test',
    ])."\n";

    $rows = rosterRows(rosterPreview($this, $csv)->assertOk());

    // A quoted line break keeps "Budi" on one spreadsheet row, as a spreadsheet shows it.
    expect(array_keys($rows))->toBe([2, 3, 4, 5, 6, 7, 8, 9, 10]);

    foreach ([2, 3, 4, 5] as $line) {
        expect($rows[$line]['issues'])->toBe(['name_invalid'], "line {$line}");
    }

    foreach ([6, 7, 8, 9] as $line) {
        expect($rows[$line]['issues'])->toBe(['email_invalid'], "line {$line}");
    }

    expect($rows[10]['status'])->toBe('ready');
});

test('regression: values that start like a spreadsheet formula come back in JSON as written, and are stored as typed', function (): void {
    $csv = "nama,email,nim\n=HYPERLINK(\"http://evil.example\"),\"=cmd@example.test\",-001\n+Budi,budi@example.test,002\n@Citra,citra@example.test,003\n";

    $rows = rosterRows(rosterPreview($this, $csv)->assertOk());

    // JSON is not a spreadsheet: the `'` marker belongs to a CSV export only.
    expect($rows[2]['name'])->toBe('=HYPERLINK("http://evil.example")')
        ->and($rows[2]['email'])->toBe('=cmd@example.test')
        ->and($rows[2]['student_number'])->toBe('-001')
        ->and($rows[3]['name'])->toBe('+Budi')
        ->and($rows[4]['name'])->toBe('@Citra');

    rosterImport($this, $csv)->assertOk();

    expect(ClassroomEnrollment::query()->where('invited_email', 'budi@example.test')->value('invited_name'))->toBe('+Budi');
});

test('importing invites the ready rows by email, each with its own token, and the same file again invites nobody twice', function (): void {
    $csv = "nama,email,nim\nAni,ani@example.test,001\nBudi,budi@example.test,002\n";

    rosterImport($this, $csv)->assertOk()->assertExactJson(['data' => ['invited_count' => 2, 'skipped_count' => 0, 'invalid_count' => 0]]);

    $invitations = ClassroomEnrollment::query()->orderBy('invited_email')->get();
    $tokens = learnInvitationTokens();

    expect($invitations)->toHaveCount(2)
        ->and($invitations->pluck('status')->all())->toBe([ClassroomEnrollmentStatus::Invited, ClassroomEnrollmentStatus::Invited])
        ->and($invitations->pluck('source.value')->all())->toBe(['csv', 'csv'])
        ->and($invitations->first()->student_number)->toBe('001')
        ->and($invitations->first()->invite_expires_at->toAtomString())->toBe(now()->addDays(14)->toAtomString())
        ->and(array_keys($tokens))->toEqualCanonicalizing(['ani@example.test', 'budi@example.test'])
        ->and($tokens['ani@example.test'])->not->toBe($tokens['budi@example.test'])
        ->and(Classroom::hashToken($tokens['ani@example.test']))->toBe(ClassroomEnrollment::query()->where('invited_email', 'ani@example.test')->value('invite_token_hash'));

    rosterImport($this, $csv)->assertOk()->assertJsonPath('data.invited_count', 0)->assertJsonPath('data.skipped_count', 2);

    expect(ClassroomEnrollment::query()->count())->toBe(2);
    Notification::assertSentOnDemandTimes(ClassroomInvitationNotification::class, 2);
});

test('the invitation email carries the class, the teacher, and the link, never the CSV name or student number', function (): void {
    learnInvite($this->teacher, $this->classroom, "nama,email,nim\nAni Rahasia,ani@example.test,NIM-RAHASIA-001\n");

    Notification::assertSentOnDemand(ClassroomInvitationNotification::class, function (ClassroomInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool {
        $mail = $notification->toMail($notifiable);
        $text = implode("\n", [$mail->subject, ...$mail->introLines, ...$mail->outroLines, (string) $mail->actionUrl]);

        expect($notifiable->routes['mail'])->toBe('ani@example.test')
            ->and($mail->subject)->toBe('Undangan kelas Pemrograman Web A di Sakala')
            ->and($text)->toContain('Bu Rani')
            ->and($mail->actionUrl)->toEndWith('/kelas/gabung/'.$notification->token)
            ->and($text)->not->toContain('Ani Rahasia')
            ->and($text)->not->toContain('NIM-RAHASIA-001');

        return true;
    });
});

test('nothing in the audit trail or the log names an address, a student number, or a CSV name', function (): void {
    Log::spy();

    rosterImport($this, "nama,email,nim\nAni Rahasia,ani@example.test,NIM-RAHASIA-001\n,rusak,\n")->assertOk();

    $audit = AuditEvent::query()->where('action', 'classroom.roster_imported')->sole();
    $everything = json_encode(AuditEvent::query()->get()->toArray(), JSON_THROW_ON_ERROR);

    expect($audit->metadata)->toBe(['host_workspace_id' => $this->host->id, 'invited' => 1, 'skipped' => 0, 'invalid' => 1])
        ->and($everything)->not->toContain('ani@example.test')
        ->and($everything)->not->toContain('NIM-RAHASIA-001')
        ->and($everything)->not->toContain('Ani Rahasia');

    foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
        Log::shouldNotHaveReceived($level);
    }
});

test('an import that does not fit the places left invites nobody', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 2]);
    learnInvite($this->teacher, $this->classroom, "nama,email\nAni,ani@example.test\n");

    rosterPreview($this, "nama,email\nBudi,budi@example.test\nCitra,citra@example.test\n")
        ->assertOk()
        ->assertJsonPath('data.places_left', 1)
        ->assertJsonPath('data.fits', false);

    rosterImport($this, "nama,email\nBudi,budi@example.test\nCitra,citra@example.test\n")
        ->assertStatus(422)
        ->assertJsonPath('code', 'CLASSROOM_FULL')
        ->assertJsonPath('limit', 2)
        ->assertJsonPath('message', ClassroomFullException::MESSAGE_IMPORT);

    // The teacher reads this, so it says what a teacher can do, not "ask your teacher".
    expect(ClassroomFullException::MESSAGE_IMPORT)->not->toContain('pengajarmu');

    expect(ClassroomEnrollment::query()->count())->toBe(1);
});

test('live invitations hold their places against the class link; expired ones do not', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 1]);
    $this->classroom->update(['asks_student_number' => false]);
    learnInvite($this->teacher, $this->classroom, "nama,email\nAni,ani@example.test\n");
    $token = learnJoinToken($this->teacher, $this->classroom);
    $walkIn = User::factory()->create();

    $this->actingAs($walkIn, 'web')->postJson("/api/v1/app/classroom-invites/{$token}/accept")->assertStatus(422)->assertJsonPath('code', 'CLASSROOM_FULL');

    $this->travel(14 * 24 * 60 + 1)->minutes();
    $token = learnJoinToken($this->teacher, $this->classroom);

    $this->actingAs($walkIn, 'web')->postJson("/api/v1/app/classroom-invites/{$token}/accept")->assertCreated();
});

test('the daily email limits refuse a whole import and say how many may still go out', function (): void {
    config(['sakala.learn.invitation_emails_per_class_per_day' => 3]);
    rosterImport($this, "nama,email\nAni,ani@example.test\nBudi,budi@example.test\n")->assertOk();

    rosterImport($this, "nama,email\nCitra,citra@example.test\nDodi,dodi@example.test\n")
        ->assertStatus(429)
        ->assertJsonPath('code', 'CLASSROOM_INVITE_RATE_LIMITED')
        ->assertJsonPath('remaining', 1)
        ->assertJson(fn ($json) => $json->whereType('retry_after', 'integer')->etc());

    expect(ClassroomEnrollment::query()->count())->toBe(2);

    config(['sakala.learn.invitation_emails_per_class_per_day' => 200, 'sakala.learn.invitation_emails_per_day' => 3]);
    RateLimiter::clear('classroom-invite:class:'.$this->classroom->id);

    rosterImport($this, "nama,email\nCitra,citra@example.test\nDodi,dodi@example.test\n")->assertStatus(429)->assertJsonPath('remaining', 1);
    Notification::assertSentOnDemandTimes(ClassroomInvitationNotification::class, 2);
});

test('importing needs email delivery: 503 before the file is read', function (): void {
    config(['sakala.email_delivery_enabled' => false]);

    rosterImport($this, "nama,email\nAni,ani@example.test\n")->assertStatus(503)->assertJsonPath('code', 'EMAIL_DELIVERY_UNAVAILABLE');
    rosterPreview($this, "nama,email\nAni,ani@example.test\n")->assertOk();

    expect(ClassroomEnrollment::query()->count())->toBe(0);
});

test('a class that ended takes no roster', function (): void {
    $this->travel(4)->months();

    rosterPreview($this, "nama,email\nAni,ani@example.test\n")->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_ARCHIVED');
    rosterImport($this, "nama,email\nAni,ani@example.test\n")->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_ARCHIVED');
});

test('only teachers of the class check or import a roster', function (): void {
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Member);
    addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);
    $hostOwnerNotStaff = User::factory()->create();
    addWorkspaceMember($this->host, $hostOwnerNotStaff, WorkspaceRole::Owner);
    $otherTeacher = User::factory()->create();
    $otherClass = learnClassroom($otherTeacher, learnHost($otherTeacher));
    $csv = "nama,email\nAni,ani@example.test\n";

    foreach ([$mentor, $hostOwnerNotStaff, $otherTeacher, User::factory()->create()] as $user) {
        rosterPreview($this, $csv, $user)->assertForbidden();
        rosterImport($this, $csv, $user)->assertForbidden();
    }

    // A teacher of another class cannot reach this one through their own.
    expect($otherClass->staffRoleOf($otherTeacher))->toBe(ClassroomStaffRole::Teacher)
        ->and(ClassroomEnrollment::query()->count())->toBe(0);
});

test('the OpenAPI document describes staff, roster, invitation, and participant endpoints with their codes and types', function (): void {
    config()->set('scramble.enabled', true);
    $document = $this->getJson('/docs/api.json')->assertOk()->json();
    $paths = $document['paths'];
    $schemas = $document['components']['schemas'];
    $codesOf = function (array $response) use ($document): array {
        if (isset($response['$ref'])) {
            $response = $document['components']['responses'][basename($response['$ref'])];
        }

        $schema = $response['content']['application/json']['schema'] ?? [];

        return collect($schema['anyOf'] ?? [$schema])->flatMap(fn (array $variant): array => $variant['properties']['code']['enum'] ?? [])->all();
    };
    $classroom = '/v1/app/classrooms/{classroom}';
    $staff = $paths["{$classroom}/staff"];
    $member = $paths["{$classroom}/staff/{staff}"];
    $import = $paths["{$classroom}/roster/import"]['post']['responses'];
    $preview = $paths["{$classroom}/roster/preview"]['post']['responses'];
    $resend = $paths["{$classroom}/invitations/{invitation}/resend"]['post']['responses'];

    expect($paths["{$classroom}/participants"]['get']['responses'])->toHaveKey(200)
        ->and($codesOf($staff['post']['responses'][422]))->toContain('CLASSROOM_STAFF_NOT_ELIGIBLE')
        ->and($codesOf($staff['post']['responses'][409]))->toContain('CLASSROOM_ALREADY_STAFF')
        ->and($codesOf($member['patch']['responses'][409]))->toContain('CLASSROOM_LAST_TEACHER')
        ->and($codesOf($member['delete']['responses'][409]))->toContain('CLASSROOM_LAST_TEACHER')
        ->and($codesOf($preview[422]))->toContain('CLASSROOM_ROSTER_INVALID')
        ->and($codesOf($import[422]))->toContain('CLASSROOM_ROSTER_INVALID', 'CLASSROOM_FULL')
        ->and($codesOf($import[429]))->toContain('CLASSROOM_INVITE_RATE_LIMITED')
        ->and($codesOf($import[409]))->toContain('CLASSROOM_ARCHIVED')
        ->and($codesOf($resend[422]))->toContain('CLASSROOM_FULL')
        ->and($codesOf($resend[429]))->toContain('CLASSROOM_INVITE_RATE_LIMITED')
        ->and($paths["{$classroom}/invitations/{invitation}"]['delete']['responses'])->toHaveKey(204)
        ->and($codesOf($paths['/v1/app/workspaces/{workspace}/leave']['post']['responses'][409]))->toContain('CLASSROOM_LAST_TEACHER')
        ->and($codesOf($paths['/v1/auth/account']['delete']['responses'][409]))->toContain('CLASSROOM_LAST_TEACHER');

    $lastTeacher = $document['components']['responses']['ClassroomLastTeacherException']['content']['application/json']['schema']['properties'];
    $participant = $schemas['ClassroomParticipantResource']['properties'];
    $row = $schemas['ClassroomRosterPreviewResource']['properties']['rows']['items']['properties'];

    expect($lastTeacher['classroom_ids']['items']['type'])->toBe('string')
        ->and($participant['status']['enum'])->toBe(['invited', 'expired', 'active', 'removed', 'ended'])
        ->and($participant['source']['enum'])->toBe(['link', 'csv'])
        ->and($participant['invited_email']['type'])->toBe(['string', 'null'])
        ->and($participant['account']['type'])->toBe(['object', 'null'])
        ->and($participant['account']['properties']['github_username']['type'])->toBe(['string', 'null'])
        ->and($participant)->not->toHaveKey('email')
        ->and($participant['account']['properties'])->not->toHaveKey('email')
        ->and($row['line']['type'])->toBe('integer')
        ->and($row['issues']['items']['$ref'])->toBe('#/components/schemas/ClassroomRosterIssue')
        ->and($row['status']['$ref'])->toBe('#/components/schemas/ClassroomRosterRowStatus')
        ->and($schemas['ClassroomRosterPreviewResource']['properties']['fits']['type'])->toBe('boolean')
        ->and($schemas['ClassroomRosterImportResource']['properties']['invited_count']['type'])->toBe('integer')
        ->and($schemas['ClassroomStaffResource']['properties']['role']['enum'])->toBe(['teacher', 'mentor'])
        ->and($schemas['ClassroomStaffResource']['properties']['user']['properties'])->not->toHaveKey('email')
        ->and($schemas['ClassroomInviteResource']['properties']['kind']['enum'])->toBe(['link', 'invitation'])
        ->and($schemas['ClassroomResource']['properties']['invitations_count']['type'])->toBe('integer');
});
