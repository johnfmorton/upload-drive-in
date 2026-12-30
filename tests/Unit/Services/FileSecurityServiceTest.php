<?php

namespace Tests\Unit\Services;

use App\Models\FileUpload;
use App\Services\FileSecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FileSecurityServiceTest extends TestCase
{
    use RefreshDatabase;

    private FileSecurityService $fileSecurityService;

    protected function setUp(): void
    {
        parent::setUp();

        // Disable ClamAV for existing tests (no daemon in CI)
        config(['filesecurity.clamav.enabled' => false]);

        $this->fileSecurityService = new FileSecurityService();
        Storage::fake('public');
    }

    /** @test */
    public function it_detects_dangerous_file_extensions()
    {
        $dangerousExtensions = ['exe', 'bat', 'cmd', 'php', 'js', 'vbs'];

        foreach ($dangerousExtensions as $extension) {
            $file = UploadedFile::fake()->create("malware.{$extension}", 1024);
            $violations = $this->fileSecurityService->validateFileUpload($file);

            $this->assertNotEmpty($violations, "Should detect dangerous extension: {$extension}");
            $this->assertTrue(
                collect($violations)->contains(fn($v) => $v['type'] === 'dangerous_extension'),
                "Should flag dangerous extension: {$extension}"
            );
        }
    }

    /** @test */
    public function it_allows_safe_file_extensions()
    {
        $safeExtensions = ['pdf', 'jpg', 'png', 'txt', 'docx', 'xlsx'];

        foreach ($safeExtensions as $extension) {
            $file = UploadedFile::fake()->create("document.{$extension}", 1024);
            $violations = $this->fileSecurityService->validateFileUpload($file);

            $dangerousExtensionViolations = collect($violations)
                ->filter(fn($v) => $v['type'] === 'dangerous_extension');

            $this->assertTrue(
                $dangerousExtensionViolations->isEmpty(),
                "Should allow safe extension: {$extension}"
            );
        }
    }

    /** @test */
    public function it_detects_mime_type_mismatches()
    {
        // Create a file with PDF extension but text content
        $file = UploadedFile::fake()->createWithContent(
            'document.pdf',
            'This is plain text, not a PDF'
        );

        $violations = $this->fileSecurityService->validateFileUpload($file);

        $this->assertTrue(
            collect($violations)->contains(fn($v) => $v['type'] === 'mime_mismatch'),
            'Should detect MIME type mismatch'
        );
    }

    /** @test */
    public function it_detects_suspicious_file_content()
    {
        $suspiciousContents = [
            '<script>alert("xss")</script>',
            'eval($_POST["code"]);',
            'system("rm -rf /");',
            'shell_exec("malicious command");',
            'javascript:alert("xss")',
        ];

        foreach ($suspiciousContents as $content) {
            $file = UploadedFile::fake()->createWithContent('test.txt', $content);
            $violations = $this->fileSecurityService->validateFileUpload($file);

            $this->assertTrue(
                collect($violations)->contains(fn($v) => $v['type'] === 'suspicious_content'),
                "Should detect suspicious content: {$content}"
            );
        }
    }

    /** @test */
    public function it_validates_file_size_limits()
    {
        // Create a file larger than the default limit
        $largeFile = UploadedFile::fake()->create('large.pdf', 200 * 1024); // 200MB

        // Mock the config to set a smaller limit
        config(['upload.limits.max_file_size' => 100 * 1024 * 1024]); // 100MB

        $violations = $this->fileSecurityService->validateFileUpload($largeFile);

        $this->assertTrue(
            collect($violations)->contains(fn($v) => $v['type'] === 'size_exceeded'),
            'Should detect file size exceeded'
        );
    }

    /** @test */
    public function it_accepts_files_over_100mb_under_the_default_upload_limit()
    {
        // The size check used to read an undefined config key and fall back to 100MB
        $largeFile = UploadedFile::fake()->create('large.pdf', 200 * 1024); // 200MB

        $violations = $this->fileSecurityService->validateFileUpload($largeFile);

        $this->assertFalse(
            collect($violations)->contains(fn($v) => $v['type'] === 'size_exceeded'),
            'A 200MB file should be within the default 5GB upload limit'
        );
    }

    /** @test */
    public function it_sanitizes_filenames_properly()
    {
        $testCases = [
            '../../../etc/passwd' => 'passwd',
            'file with spaces.txt' => 'file_with_spaces.txt',
            'file@#$%^&*().txt' => 'file_________.txt',
            'very-long-filename-that-exceeds-the-maximum-allowed-length-for-filenames-in-most-filesystems-and-should-be-truncated-to-prevent-issues.txt' => 'very-long-filename-that-exceeds-the-maximum-allowed-length-for-filenames-in-most-filesystems-and-should-be-truncated-to-prevent-issues.txt',
        ];

        foreach ($testCases as $input => $expected) {
            $result = $this->fileSecurityService->sanitizeFilename($input);
            
            if (strlen($expected) > 255) {
                $this->assertLessThanOrEqual(255, strlen($result));
            } else {
                $this->assertEquals($expected, $result);
            }
            
            // Ensure no path traversal characters remain
            $this->assertStringNotContainsString('..', $result);
            $this->assertStringNotContainsString('/', $result);
        }
    }

    /** @test */
    public function it_identifies_safe_preview_types()
    {
        $safeMimeTypes = [
            'image/jpeg',
            'image/png',
            'image/gif',
            'application/pdf',
            'text/plain',
            'text/csv',
        ];

        foreach ($safeMimeTypes as $mimeType) {
            $this->assertTrue(
                $this->fileSecurityService->isPreviewSafe($mimeType),
                "Should consider {$mimeType} safe for preview"
            );
        }
    }

    /** @test */
    public function it_identifies_unsafe_preview_types()
    {
        $unsafeMimeTypes = [
            'application/x-executable',
            'application/x-msdownload',
            'application/x-dosexec',
            'application/octet-stream',
            'text/x-php',
        ];

        foreach ($unsafeMimeTypes as $mimeType) {
            $this->assertFalse(
                $this->fileSecurityService->isPreviewSafe($mimeType),
                "Should consider {$mimeType} unsafe for preview"
            );
        }
    }

    /** @test */
    public function it_validates_existing_files()
    {
        // Create a test file with dangerous extension
        $file = FileUpload::factory()->create([
            'original_filename' => 'malware.exe',
            'mime_type' => 'application/x-executable',
            'file_size' => 1024,
        ]);

        $violations = $this->fileSecurityService->validateExistingFile($file);

        // Should have at least one violation (file not found or dangerous extension)
        $this->assertNotEmpty($violations);
        
        // Check if it's either a dangerous extension or file not found violation
        $hasDangerousExtension = collect($violations)->contains(fn($v) => $v['type'] === 'dangerous_extension');
        $hasFileNotFound = collect($violations)->contains(fn($v) => $v['type'] === 'file_not_found');
        
        $this->assertTrue($hasDangerousExtension || $hasFileNotFound);
    }

    /** @test */
    public function it_handles_missing_files_gracefully()
    {
        $file = FileUpload::factory()->create([
            'filename' => 'nonexistent-file.pdf',
            'original_filename' => 'document.pdf',
        ]);

        $violations = $this->fileSecurityService->validateExistingFile($file);

        $this->assertNotEmpty($violations);
        $this->assertTrue(
            collect($violations)->contains(fn($v) => $v['type'] === 'file_not_found')
        );
    }

    /** @test */
    public function it_categorizes_violations_by_severity()
    {
        $file = UploadedFile::fake()->create('malware.exe', 1024);
        $violations = $this->fileSecurityService->validateFileUpload($file);

        $highSeverityViolations = collect($violations)
            ->filter(fn($v) => $v['severity'] === 'high');

        $this->assertNotEmpty($highSeverityViolations);
    }

    /** @test */
    public function it_provides_descriptive_violation_messages()
    {
        $file = UploadedFile::fake()->create('script.exe', 1024);
        $violations = $this->fileSecurityService->validateFileUpload($file);

        foreach ($violations as $violation) {
            $this->assertArrayHasKey('type', $violation);
            $this->assertArrayHasKey('message', $violation);
            $this->assertArrayHasKey('severity', $violation);
            $this->assertNotEmpty($violation['message']);
        }
    }

    /** @test */
    public function it_skips_content_scanning_for_large_files()
    {
        // Create a file larger than the scan limit
        $largeFile = UploadedFile::fake()->createWithContent(
            'large.txt',
            str_repeat('A', 60 * 1024 * 1024) // 60MB
        );

        $violations = $this->fileSecurityService->validateFileUpload($largeFile);

        // Should not have content-based violations due to size limit
        $contentViolations = collect($violations)
            ->filter(fn($v) => $v['type'] === 'suspicious_content');

        $this->assertTrue($contentViolations->isEmpty());
    }

    /** @test */
    public function it_accepts_documents_and_archives()
    {
        $files = [
            'book.epub' => $this->zipContent(['mimetype' => 'application/epub+zip', 'a.xhtml' => '<html/>']),
            'files.zip' => $this->zipContent(['notes.txt' => 'hello']),
            'letter.docx' => $this->zipContent(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w/>']),
            'report.pdf' => "%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF",
            'old.doc' => hex2bin('D0CF11E0A1B11AE1').str_repeat("\0", 600),
        ];

        foreach ($files as $name => $content) {
            $this->assertSame([], $this->fileSecurityService->validateFileUpload($this->realFile($name, $content)), $name);
        }
    }

    /** @test */
    public function it_blocks_and_logs_a_windows_program_with_a_document_extension()
    {
        Log::spy();

        $violations = $this->fileSecurityService->validateFileUpload(
            $this->realFile('report.pdf', "MZ\x90\x00".str_repeat("\0", 200))
        );

        $this->assertSame('File type is not allowed: Windows program', $violations[0]['message']);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn ($message, $context) => $message === 'Upload rejected by security checks'
                && $context['original_name'] === 'report.pdf'
                && str_contains($context['violations'][0], 'suspicious_signature')
        );
    }

    /** @test */
    public function it_blocks_office_files_with_macros()
    {
        $withMacro = $this->zipContent(['[Content_Types].xml' => '<Types/>', 'word/vbaProject.bin' => 'x']);
        $macroStream = mb_convert_encoding('_VBA_PROJECT', 'UTF-16LE');
        $ole = hex2bin('D0CF11E0A1B11AE1');

        $files = [
            'plain.docm' => $this->zipContent(['word/document.xml' => '<w/>']),
            'renamed.docx' => $withMacro,
            'renamed-part.docx' => $this->zipContent(['[Content_Types].xml' => '<Override PartName="/word/x.bin" ContentType="application/vnd.ms-office.vbaProject"/>', 'word/x.bin' => 'x']),
            'encoded.docx' => $this->zipContent(['[Content_Types].xml' => '<Override ContentType="application/vnd.ms-office.vba&#80;ro&#x6A;ect"/>']),
            'excel4.xlsx' => $this->zipContent(['[Content_Types].xml' => mb_convert_encoding('<Override ContentType="application/vnd.ms-excel.macrosheet+xml"/>', 'UTF-16'), 'xl/a.xml' => 'x']),
            'old.xls' => $ole.str_repeat("\0", 600).$macroStream,
            // The stream name is split between two 1MB reads
            'big.doc' => $ole.str_repeat("\0", 1024 * 1024 - 8 - 10).$macroStream.'end',
            'zipped.zip' => $this->zipContent(['reports/budget.XLSM' => 'x']),
        ];

        foreach ($files as $name => $content) {
            $this->assertContains('office_macro', $this->violationTypes($name, $content), $name);
        }
    }

    /** @test */
    public function it_blocks_zips_that_contain_programs()
    {
        foreach ([
            'setup.exe', 'docs/Invoice.PDF.EXE', 'setup.exe.', 'a\\b\\run.bat', 'script.js',
            'Tool.app/Contents/MacOS/Tool', 'shortcut.lnk',
        ] as $entry) {
            $content = $this->zipContent(['readme.txt' => 'hi', $entry => 'x']);

            $this->assertContains('dangerous_archive_content', $this->violationTypes('files.zip', $content), $entry);
        }
    }

    /** @test */
    public function it_names_the_file_to_remove_from_a_zip()
    {
        $file = $this->realFile('files.zip', $this->zipContent(['tools/setup.exe' => 'x']));

        $this->assertStringContainsString("Remove 'setup.exe'", $this->fileSecurityService->validateFileUpload($file)[0]['message']);
    }

    /** @test */
    public function it_blocks_damaged_zips()
    {
        $content = substr($this->zipContent(['setup.exe' => str_repeat('x', 500)]), 0, 40);

        $this->assertContains('unreadable_archive', $this->violationTypes('files.zip', $content));

        $this->assertContains('unreadable_archive', $this->violationTypes('letter.docx', $this->zipContent(['word/document.xml' => '<w/>'])));

        foreach ([
            ['[Content_Types].xml' => '<Types/>', '[content_types].XML' => '<Types/>'],
            ['[Content_Types].xml' => '<!DOCTYPE t [<!ENTITY a "vba">]><Types/>'],
            ['[Content_Types].xml' => ''],
        ] as $entries) {
            $this->assertContains('unreadable_archive', $this->violationTypes('letter.docx', $this->zipContent($entries)));
        }

        // PHP can't open a ZIP with junk in front of it, but some unzip tools can
        $prefixed = 'junk'.$this->zipContent(['setup.exe' => 'x']);
        $this->assertContains('unreadable_archive', $this->violationTypes('files.zip', $prefixed));
    }

    /** @test */
    public function it_allows_javascript_in_epubs_and_ordinary_names_in_zips()
    {
        $this->assertSame([], $this->violationTypes('book.epub', $this->zipContent(['mimetype' => 'application/epub+zip', 'js/page.js' => 'x'])));
        $this->assertSame([], $this->violationTypes('files.zip', $this->zipContent(['my.application/notes.txt' => 'x', 'exe' => 'x', 'photo.jpg' => 'x'])));
    }

    private function violationTypes(string $name, string $content): array
    {
        return array_column($this->fileSecurityService->validateFileUpload($this->realFile($name, $content)), 'type');
    }

    /**
     * UploadedFile::fake() guesses the MIME type from the name, so use a real file.
     */
    private function realFile(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, $content);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, $name, null, null, true);
    }

    private function zipContent(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $content = file_get_contents($path);
        unlink($path);

        return $content;
    }
}
