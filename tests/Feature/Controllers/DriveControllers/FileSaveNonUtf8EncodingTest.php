<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\LocalFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Feature\BaseFeatureTest;

/**
 * The editor receives a text file decoded as UTF-8. Bytes that are not valid
 * UTF-8 reach it as U+FFFD, and a leading BOM is dropped. Saving that text
 * must not destroy the original file.
 */
class FileSaveNonUtf8EncodingTest extends BaseFeatureTest
{
    private const BOM = "\xEF\xBB\xBF";

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    public function test_saving_a_latin1_file_is_refused_and_keeps_the_original_bytes(): void
    {
        $latin1 = "caf\xe9 cr\xe8me\n";
        $file = $this->uploadText('latin1.txt', $latin1);
        $this->assertSame('text', $file->file_type);

        // What the browser posts back: every invalid byte decoded as U+FFFD.
        $response = $this->postSave($file, "caf\u{FFFD} cr\u{FFFD}me\nedited\n");

        $response->assertStatus(422)->assertJson(['status' => false]);
        $this->assertStringContainsString('UTF-8', $response->json('message'));
        $this->assertSame(bin2hex($latin1), bin2hex(file_get_contents($file->getPrivatePathNameForFile())));
    }

    public function test_saving_is_refused_when_the_invalid_byte_is_deep_inside_a_large_file(): void
    {
        $original = str_repeat("\u{00E9}", 1500000) . "\xe9\n";
        $file = $this->uploadText('large-latin1.txt', $original);
        $this->assertSame('text', $file->file_type);

        $response = $this->postSave($file, 'edited');

        $response->assertStatus(422)->assertJson(['status' => false]);
        $this->assertSame(md5($original), md5_file($file->getPrivatePathNameForFile()));
    }

    public function test_saving_a_utf8_file_with_a_bom_keeps_the_bom(): void
    {
        $file = $this->uploadText('bom.csv', self::BOM . "name,city\nJos\u{00E9},M\u{00FC}nchen\n");
        $this->assertSame('text', $file->file_type);

        // The browser strips the BOM while decoding, so the editor never has it.
        $edited = "name,city\nJos\u{00E9},M\u{00FC}nchen\nedited\n";
        $this->postSave($file, $edited)->assertOk()->assertJson(['status' => true]);

        $this->assertSame(
            bin2hex(self::BOM . $edited),
            bin2hex(file_get_contents($file->getPrivatePathNameForFile()))
        );
    }

    public function test_saving_a_bom_file_does_not_double_a_bom_sent_by_the_client(): void
    {
        $file = $this->uploadText('bom2.csv', self::BOM . "a,b\n");

        $edited = self::BOM . "a,b\nc,d\n";
        $this->postSave($file, $edited)->assertOk();

        $this->assertSame(bin2hex($edited), bin2hex(file_get_contents($file->getPrivatePathNameForFile())));
    }

    public function test_saving_a_large_valid_utf8_file_still_works(): void
    {
        // Odd byte offset, so 2-byte characters straddle any even read boundary.
        $file = $this->uploadText('large-utf8.txt', 'x' . str_repeat("\u{00E9}", 1500000) . "\n");
        $this->assertSame('text', $file->file_type);

        $edited = "caf\u{00E9} \u{65E5}\u{672C}\n";
        $this->postSave($file, $edited)->assertOk()->assertJson(['status' => true]);

        $this->assertSame($edited, file_get_contents($file->getPrivatePathNameForFile()));
    }

    private function uploadText(string $name, string $bytes): LocalFile
    {
        $this->postUpload([UploadedFile::fake()->createWithContent($name, $bytes)], '');

        return LocalFile::where('filename', $name)->firstOrFail();
    }

    private function postSave(LocalFile $file, string $content): TestResponse
    {
        return $this->postJson(route('drive.save-file'), ['id' => $file->id, 'content' => $content]);
    }
}
