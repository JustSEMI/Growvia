<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use App\Support\DatabaseBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Phar;
use PharData;
use Tests\TestCase;

class BackupImportTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $createdFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->createdFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        parent::tearDown();
    }

    private function token(User $user, string $name = 'mobile-test'): string
    {
        $token = $user->createToken($name, ['mobile:access'], now()->addDay());
        $token->accessToken->forceFill(['account_version' => $user->auth_version])->save();

        return $token->plainTextToken;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function apiPost(string $path, ?string $token = null, array $data = []): TestResponse
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');

        $headers = ['Accept' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->post('https://localhost/api/v1/'.$path, $data, $headers);
    }

    public function test_admin_can_import_sql_gzip_and_tgz_and_restore_stored_backup_via_api_and_web(): void
    {
        $executed = [];
        $fake = new DatabaseBackup(600, function (string $sqlPath) use (&$executed): void {
            $executed[] = (string) file_get_contents($sqlPath);
        });
        $this->app->instance(DatabaseBackup::class, $fake);

        $member = User::factory()->create();
        $memberToken = $this->token($member, 'member-mobile');
        $admin = User::factory()->admin()->create();
        $adminToken = $this->token($admin, 'admin-mobile');

        $sqlDump = "-- MariaDB dump 10.19\nSET NAMES utf8mb4;\nINSERT INTO settings VALUES ('tank_min', '20');\n";
        $sqlFile = UploadedFile::fake()->createWithContent('restore.sql', $sqlDump);

        $this->apiPost('backups/import', null, ['file' => $sqlFile])->assertUnauthorized();
        $this->apiPost('backups/import', $memberToken, ['file' => $sqlFile])->assertForbidden();

        $res = $this->apiPost('backups/import', $adminToken, ['file' => $sqlFile])
            ->assertOk()
            ->assertJsonStructure(['backup' => ['name', 'size', 'created_at'], 'message']);

        $storedName = (string) $res->json('backup.name');
        $this->assertMatchesRegularExpression('/^growvia-\d{8}-\d{6}\.sql$/', $storedName);
        $this->createdFiles[] = $fake->directory().DIRECTORY_SEPARATOR.$storedName;
        $this->assertCount(1, $executed);
        $this->assertStringContainsString('INSERT INTO settings', $executed[0]);

        // Unggah .sql.gz
        $gzPath = tempnam(sys_get_temp_dir(), 'gz-test-').'.sql.gz';
        $this->createdFiles[] = $gzPath;
        $gz = gzopen($gzPath, 'wb9');
        $this->assertNotFalse($gz);
        gzwrite($gz, "-- MySQL dump\nCREATE TABLE demo (id INT);\n");
        gzclose($gz);
        $gzUpload = new UploadedFile($gzPath, 'archive.sql.gz', 'application/gzip', null, true);

        $gzRes = $this->apiPost('backups/import', $adminToken, ['file' => $gzUpload])->assertOk();
        $this->createdFiles[] = $fake->directory().DIRECTORY_SEPARATOR.(string) $gzRes->json('backup.name');
        $this->assertCount(2, $executed);
        $this->assertStringContainsString('CREATE TABLE demo', $executed[1]);

        // Unggah .tgz
        $tarBase = tempnam(sys_get_temp_dir(), 'tgz-test-');
        $tarPath = $tarBase.'.tar';
        $tgzPath = $tarPath.'.gz';
        @unlink($tarBase);
        $this->createdFiles[] = $tarPath;
        $this->createdFiles[] = $tgzPath;
        $phar = new PharData($tarPath);
        $phar->addFromString('growvia-20261205-000001.sql', "-- MariaDB dump\nSET @ok = 1;\n");
        $phar->compress(Phar::GZ);
        $tgzUpload = new UploadedFile($tgzPath, 'archive.tgz', 'application/gzip', null, true);

        $tgzRes = $this->apiPost('backups/import', $adminToken, ['file' => $tgzUpload])->assertOk();
        $this->createdFiles[] = $fake->directory().DIRECTORY_SEPARATOR.(string) $tgzRes->json('backup.name');
        $this->assertCount(3, $executed);
        $this->assertStringContainsString('SET @ok = 1', $executed[2]);

        // Restore berkas cadangan yang tersimpan lewat API dan Web.
        $this->apiPost('backups/'.$storedName.'/restore', $adminToken)
            ->assertOk()
            ->assertJsonPath('message', 'Database berhasil dipulihkan dari '.$storedName.'.');
        $this->assertCount(4, $executed);

        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->actingAs($admin)
            ->post(route('dashboard.backup.restore', $storedName))
            ->assertRedirect();
        $this->assertCount(5, $executed);

        $this->actingAs($admin)
            ->get(route('dashboard.backup.index'))
            ->assertOk()
            ->assertSee('Impor database')
            ->assertSee('Pulihkan');

        $this->assertSame(5, ActivityLog::query()->where('action', 'backup.imported')->count());
    }

    public function test_invalid_or_malicious_backup_files_are_rejected_with_422(): void
    {
        $called = false;
        $fake = new DatabaseBackup(600, function () use (&$called): void {
            $called = true;
        });
        $this->app->instance(DatabaseBackup::class, $fake);

        $admin = User::factory()->admin()->create();
        $token = $this->token($admin);

        $wrongExt = UploadedFile::fake()->createWithContent('notes.txt', 'INSERT INTO users VALUES (1);');
        $this->apiPost('backups/import', $token, ['file' => $wrongExt])->assertStatus(422);

        $htmlPayload = UploadedFile::fake()->createWithContent('page.sql', '<html><body>not sql</body></html>');
        $this->apiPost('backups/import', $token, ['file' => $htmlPayload])->assertStatus(422);

        $binaryPayload = UploadedFile::fake()->createWithContent('bad.sql', "CREATE TABLE a;\0binary");
        $this->apiPost('backups/import', $token, ['file' => $binaryPayload])->assertStatus(422);

        $this->assertFalse($called);
    }
}
