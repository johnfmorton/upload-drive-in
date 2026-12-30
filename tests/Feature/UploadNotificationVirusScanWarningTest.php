<?php

namespace Tests\Feature;

use App\Mail\AdminBatchUploadNotification;
use App\Mail\ClientBatchUploadConfirmation;
use App\Models\FileUpload;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UploadNotificationVirusScanWarningTest extends TestCase
{
    use RefreshDatabase;

    private const WARNING = 'Not scanned for viruses.';

    private function notification(int $files = 1): AdminBatchUploadNotification
    {
        $uploader = User::factory()->create();

        return new AdminBatchUploadNotification(
            FileUpload::factory()->count($files)->create(['uploaded_by_user_id' => $uploader->id]),
            $uploader
        );
    }

    public function test_recipient_is_warned_when_virus_scanning_is_off()
    {
        config(['filesecurity.clamav.enabled' => false]);

        $mail = $this->notification();

        $mail->assertSeeInHtml(self::WARNING);
        $mail->assertSeeInHtml('this file has not been checked for malware');
        $mail->assertSeeInText(self::WARNING);
    }

    public function test_warning_is_plural_for_several_files()
    {
        config(['filesecurity.clamav.enabled' => false]);

        $this->notification(2)->assertSeeInHtml('these files have not been checked for malware');
    }

    public function test_no_warning_when_virus_scanning_is_on()
    {
        config(['filesecurity.clamav.enabled' => true]);

        $mail = $this->notification();

        $mail->assertDontSeeInHtml(self::WARNING);
        $mail->assertDontSeeInText(self::WARNING);
    }

    public function test_uploader_confirmation_has_no_warning()
    {
        config(['filesecurity.clamav.enabled' => false]);

        $mail = new ClientBatchUploadConfirmation(FileUpload::factory()->count(1)->create(), 'https://example.com/unsubscribe');

        $mail->assertDontSeeInHtml(self::WARNING);
    }
}
