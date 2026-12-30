<?php

use App\Contracts\LlmDriver;
use App\Models\Client;
use App\Models\Document;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Shared\OLE;
use PhpOffice\PhpSpreadsheet\Shared\OLE\PPS;
use PhpOffice\PhpSpreadsheet\Shared\OLE\PPS\Root;

uses(RefreshDatabase::class);

beforeEach(function () {
    setPermissionsTeamId(null);
    Queue::fake();
    Storage::fake('local');
    seedDocumentTypes([['label' => 'Task', 'key' => 'task', 'is_task' => true]]);

    $this->org = Organization::create(['name' => 'Test Org']);
    $this->client = Client::create([
        'organization_id' => $this->org->id,
        'company_name' => 'Test Client',
        'contact_name' => 'Jane Doe',
        'contact_phone' => '555-1234',
    ]);
    $this->project = Project::create(['name' => 'Test Project', 'client_id' => $this->client->id]);

    $this->user = User::factory()->create(['email' => 'lead@example.com']);
    $this->penny = User::factory()->create(['first_name' => 'Penny', 'last_name' => 'Fitzgerald', 'email' => 'penny@example.com']);
    $this->org->users()->attach($this->user->id, ['role' => 'org-admin']);
    $this->org->users()->attach($this->penny->id, ['role' => 'team-member']);
    setPermissionsTeamId($this->org->id);

    $this->actingAs($this->user);
});

function emlFile(string $to = 'Penny Fitzgerald <penny@example.com>', string $messageId = 'one@example.org', string $name = 'message.eml'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, implode("\r\n", [
        'From: Casey Customer <casey@example.org>',
        "To: {$to}",
        'Subject: =?UTF-8?Q?Caf=C3=A9_menu?=',
        'Date: Mon, 07 Dec 2026 10:00:00 -0500',
        "Message-ID: <{$messageId}>",
        'MIME-Version: 1.0',
        'Content-Type: multipart/mixed; boundary="b1"',
        '',
        '--b1',
        'Content-Type: text/plain; charset=utf-8',
        '',
        'Please update the menu by Friday.',
        '',
        '> On Sunday, Lee wrote:',
        '> The prices changed.',
        '--b1',
        'Content-Type: text/plain; name="prices.txt"',
        'Content-Disposition: attachment; filename="prices.txt"',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode('coffee 4.50'),
        '--b1--',
        '',
    ]));
}

/**
 * One storage of an Outlook .msg file: a stream per property, plus the table describing them.
 *
 * @param  array<int, string>  $strings  text by MAPI property id
 * @param  list<PPS>  $children
 * @return list<PPS>
 */
function msgStorage(int $headerSize, array $strings, string $fixedProperties = '', array $children = [], ?string $binary = null): array
{
    $stream = fn (string $name, string $data): PPS => new PPS(null, OLE::ascToUcs($name), OLE::OLE_PPS_TYPE_FILE, null, null, null, null, null, $data, []);
    $table = str_repeat("\0", $headerSize).$fixedProperties;

    foreach ($strings as $id => $text) {
        $data = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $children[] = $stream(sprintf('__substg1.0_%04X001F', $id), $data);
        $table .= pack('vvVVV', 0x001F, $id, 6, strlen($data) + 2, 0);
    }

    if ($binary !== null) {
        $children[] = $stream('__substg1.0_37010102', $binary);
        $table .= pack('vvVVV', 0x0102, 0x3701, 6, strlen($binary), 0);
    }

    return [...$children, $stream('__properties_version1.0', $table)];
}

/**
 * @param  array<int, string>  $strings  message text to change, by MAPI property id
 */
function msgFile(string $recipientAddress = 'penny@example.com', string $addressType = 'SMTP', array $strings = []): UploadedFile
{
    $folder = fn (string $name, array $children): PPS => new PPS(null, OLE::ascToUcs($name), OLE::OLE_PPS_TYPE_DIR, null, null, null, null, null, null, $children);
    $integer = fn (int $id, int $value): string => pack('vvVVV', 0x0003, $id, 6, $value, 0);
    // Windows file time: 100ns steps since 1601.
    $sentAt = pack('vvVP', 0x0040, 0x0039, 6, (strtotime('2026-12-07 15:00:00 UTC') + 11644473600) * 10000000);

    $children = msgStorage(32, $strings + [
        0x001A => 'IPM.Note',
        0x0037 => 'Café menu',
        0x0C1A => 'Casey Customer',
        0x0C1F => 'casey@example.org',
        0x1000 => "Please update the menu by Friday.\r\n\r\nOn Sunday, Lee wrote:\r\nThe prices changed.",
        0x1035 => '<one@example.org>',
    ], $sentAt.$integer(0x340D, 0x00040000), [
        $folder('__recip_version1.0_#00000000', msgStorage(8, [
            0x3001 => 'Penny Fitzgerald',
            0x3002 => $addressType,
            0x3003 => $recipientAddress,
        ], $integer(0x0C15, 1))),
        $folder('__attach_version1.0_#00000000', msgStorage(8, [
            0x3707 => 'prices.txt',
        ], $integer(0x3705, 1), binary: 'coffee 4.50')),
        $folder('__attach_version1.0_#00000001', msgStorage(8, [], $integer(0x3705, 5), [
            $folder('__substg1.0_3701000D', msgStorage(24, [0x0037 => 'Old menu', 0x1000 => 'Tea was 2.00'])),
        ])),
    ]);

    $handle = fopen('php://temp', 'w+b');
    (new Root(null, null, $children))->save($handle);

    return UploadedFile::fake()->createWithContent('message.msg', (string) stream_get_contents($handle, -1, 0));
}

/**
 * @param  array<string, string|null>  $fields
 */
function fakeEmailExtraction(array $fields = []): void
{
    test()->mock(LlmDriver::class)->shouldReceive('call')->andReturn(['status' => 'success', 'content' => ['records' => [[
        'name' => 'Update the menu', 'priority' => null, 'task_status' => null, 'due_at' => '2026-12-11',
        'assignee' => null, 'start_date' => null, 'description' => 'Use <new> prices.', 'tag' => null, 'predecessor' => null,
        ...$fields,
    ]]]]);
}

it('creates a task from an email and keeps the email on it', function () {
    fakeEmailExtraction(['assignee' => 'penny@example.com']);

    $this->postJson("/projects/{$this->project->id}/task-emails", ['file' => emlFile()])
        ->assertCreated()
        ->assertJsonPath('name', 'Update the menu')
        ->assertJsonPath('assignee_id', $this->penny->id)
        ->assertJsonMissingPath('media');

    $task = Document::where('project_id', $this->project->id)->sole();

    expect($task->type)->toBe('task')
        ->and($task->due_at)->toStartWith('2026-12-11')
        ->and($task->content)->toContain('&lt;new&gt;')
        ->and($task->metadata['created_from'])->toBe('email')
        ->and($task->comments()->sole()->body)->toContain('Café menu')
        ->and($task->getFirstMedia('emails')->disk)->toBe('local');

    $this->getJson("/projects/{$this->project->id}/documents/{$task->id}/emails")
        ->assertOk()
        ->assertJsonCount(1, 'emails')
        ->assertJsonPath('emails.0.subject', 'Café menu')
        ->assertJsonPath('emails.0.from.0.email', 'casey@example.org')
        ->assertJsonPath('emails.0.attachments.0.name', 'prices.txt')
        ->assertSee('The prices changed.');
});

it('assigns the only organization member the email was sent to when the AI names nobody', function () {
    fakeEmailExtraction();

    $this->postJson("/projects/{$this->project->id}/task-emails", ['file' => emlFile('penny@example.com, outsider@example.org')])
        ->assertCreated()
        ->assertJsonPath('assignee_id', $this->penny->id);
});

it('leaves the task unassigned when several members were sent the email', function () {
    fakeEmailExtraction();

    $this->postJson("/projects/{$this->project->id}/task-emails", ['file' => emlFile('penny@example.com, lead@example.com')])
        ->assertCreated()
        ->assertJsonPath('assignee_id', null);
});

it('still creates a task named after the subject when the AI fails', function () {
    $this->mock(LlmDriver::class)->shouldReceive('call')->andReturn(['status' => 'error', 'message' => 'boom']);

    $this->postJson("/projects/{$this->project->id}/task-emails", ['file' => emlFile()])
        ->assertCreated()
        ->assertJsonPath('name', 'Café menu');
});

it('adds later emails to a task but not the same one twice', function () {
    $task = $this->project->documents()->create(['type' => 'task', 'name' => 'Menu', 'content' => 'x']);
    $url = "/projects/{$this->project->id}/documents/{$task->id}/emails";

    $this->postJson($url, ['file' => emlFile()])->assertOk()->assertJsonCount(1, 'emails');
    $this->postJson($url, ['file' => emlFile(messageId: 'two@example.org')])->assertOk()->assertJsonCount(2, 'emails');
    $this->postJson($url, ['file' => emlFile()])->assertUnprocessable()->assertJsonValidationErrors('file');
});

it('downloads attachments and the original email', function () {
    $task = $this->project->documents()->create(['type' => 'task', 'name' => 'Menu', 'content' => 'x']);
    $email = $this->postJson("/projects/{$this->project->id}/documents/{$task->id}/emails", ['file' => emlFile()])->json('emails.0');

    expect($this->get($email['attachments'][0]['url'])->assertOk()->assertDownload('prices.txt')->streamedContent())->toBe('coffee 4.50')
        ->and($this->get($email['download_url'])->assertOk()->streamedContent())->toContain('Message-ID: <one@example.org>');
});

it('creates a task from an Outlook email and keeps the original', function () {
    fakeEmailExtraction();

    $taskId = $this->postJson("/projects/{$this->project->id}/task-emails", ['file' => msgFile()])
        ->assertCreated()
        ->assertJsonPath('assignee_id', $this->penny->id)
        ->json('id');

    $email = $this->getJson("/projects/{$this->project->id}/documents/{$taskId}/emails")
        ->assertOk()
        ->assertJsonPath('emails.0.subject', 'Café menu')
        ->assertJsonPath('emails.0.from.0', ['name' => 'Casey Customer', 'email' => 'casey@example.org'])
        ->assertJsonPath('emails.0.to.0.email', 'penny@example.com')
        ->assertJsonPath('emails.0.attachments.0.name', 'prices.txt')
        ->assertSee('The prices changed.')
        ->json('emails.0');

    expect(strtotime($email['sent_at']))->toBe(strtotime('2026-12-07 15:00:00 UTC'))
        ->and($this->get($email['attachments'][0]['url'])->assertOk()->streamedContent())->toBe('coffee 4.50')
        ->and($email['attachments'][1]['name'])->toBe('Old menu.txt')
        ->and($this->get($email['attachments'][1]['url'])->assertOk()->streamedContent())->toContain('Tea was 2.00');

    $this->get($email['download_url'])->assertOk()->assertDownload('cafe-menu.msg');
});

it('takes the sender from the internet headers when Outlook only gives an Exchange path', function () {
    $task = $this->project->documents()->create(['type' => 'task', 'name' => 'Menu', 'content' => 'x']);

    $this->postJson("/projects/{$this->project->id}/documents/{$task->id}/emails", ['file' => msgFile(strings: [
        0x0C1F => '/O=ORG/OU=GROUP/CN=RECIPIENTS/CN=CASEY',
        0x007D => "From: Casey Customer <casey@example.org>\r\nMessage-ID: <one@example.org>",
    ])])
        ->assertOk()
        ->assertJsonPath('emails.0.from.0.email', 'casey@example.org');
});

it('matches Exchange recipients by name when Outlook gives no email address', function () {
    fakeEmailExtraction();

    $this->postJson("/projects/{$this->project->id}/task-emails", ['file' => msgFile('/O=ORG/OU=GROUP/CN=RECIPIENTS/CN=PENNY', 'EX')])
        ->assertCreated()
        ->assertJsonPath('assignee_id', $this->penny->id);
});

it('recognizes the same email saved as .eml and .msg', function () {
    $task = $this->project->documents()->create(['type' => 'task', 'name' => 'Menu', 'content' => 'x']);
    $url = "/projects/{$this->project->id}/documents/{$task->id}/emails";

    $this->postJson($url, ['file' => emlFile()])->assertOk();
    $this->postJson($url, ['file' => msgFile()])->assertUnprocessable()->assertJsonValidationErrors('file');
});

it('rejects files that are not emails', function (string $name, string $content) {
    $this->postJson("/projects/{$this->project->id}/task-emails", ['file' => UploadedFile::fake()->createWithContent($name, $content)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('file');

    expect(Document::count())->toBe(0);
})->with([
    'wrong extension' => ['notes.txt', 'hello'],
    'not an email' => ['notes.eml', 'hello'],
    'broken Outlook file' => ['notes.msg', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1broken"],
]);

it('blocks people outside the organization', function () {
    $task = $this->project->documents()->create(['type' => 'task', 'name' => 'Menu', 'content' => 'x']);
    $this->actingAs(User::factory()->create());

    expect($this->getJson("/projects/{$this->project->id}/documents/{$task->id}/emails")->status())->toBeIn([403, 404])
        ->and($this->postJson("/projects/{$this->project->id}/task-emails", ['file' => emlFile()])->status())->toBeIn([403, 404]);
});
