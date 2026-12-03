<?php

namespace Tests\Feature\Controllers\DriveControllers;

use App\Models\LocalFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\BaseFeatureTest;
use ZipArchive;

/**
 * Entry names inside the zip produced when a folder is downloaded.
 */
class FolderZipEntryNamesTest extends BaseFeatureTest
{
    private ?string $storageLink = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUserUsingSetup();
        $this->setupStoragePathPost();
    }

    protected function tearDown(): void
    {
        if ($this->storageLink !== null && is_link($this->storageLink)) {
            unlink($this->storageLink);
        }
        parent::tearDown();
    }

    public function test_root_folder_keeps_its_name_and_inner_structure(): void
    {
        $this->upload(['docs/a.txt' => 'aaa', 'docs/sub/b.txt' => 'bbb']);

        $this->assertSame(
            ['docs/a.txt' => 'aaa', 'docs/sub/b.txt' => 'bbb'],
            $this->downloadZip([$this->folder('docs')])
        );
    }

    public function test_nested_folder_starts_at_its_own_name(): void
    {
        $this->upload(['clients/acme/reports/q1.txt' => 'q1', 'clients/acme/reports/old/q0.txt' => 'q0']);

        $this->assertSame(
            ['reports/old/q0.txt' => 'q0', 'reports/q1.txt' => 'q1'],
            $this->downloadZip([$this->folder('reports', 'clients/acme')])
        );
    }

    public function test_deeply_nested_files_keep_every_level(): void
    {
        $this->upload(['top/l1/l2/l3/l4/deep.txt' => 'deep', 'top/l1/mid.txt' => 'mid']);

        $this->assertSame(
            ['top/l1/l2/l3/l4/deep.txt' => 'deep', 'top/l1/mid.txt' => 'mid'],
            $this->downloadZip([$this->folder('top')])
        );
    }

    public function test_folder_names_with_spaces_dots_and_unicode(): void
    {
        $this->upload([
            'My Docs v1.2/Año nuevo/résumé final.txt' => 'cv',
            'My Docs v1.2/notes (draft).txt' => 'notes',
        ]);

        $this->assertSame(
            ['My Docs v1.2/Año nuevo/résumé final.txt' => 'cv', 'My Docs v1.2/notes (draft).txt' => 'notes'],
            $this->downloadZip([$this->folder('My Docs v1.2')])
        );
    }

    public function test_two_selected_folders(): void
    {
        $this->upload(['docs/a.txt' => 'aaa', 'pics/b.txt' => 'bbb']);

        $this->assertSame(
            ['docs/a.txt' => 'aaa', 'pics/b.txt' => 'bbb'],
            $this->downloadZip([$this->folder('docs'), $this->folder('pics')])
        );
    }

    public function test_folder_together_with_a_file_from_another_folder(): void
    {
        $this->upload(['docs/a.txt' => 'aaa', 'other/place/c.txt' => 'ccc', 'root.txt' => 'root']);

        $this->assertSame(
            ['docs/a.txt' => 'aaa', 'other/place/c.txt' => 'ccc', 'root.txt' => 'root'],
            $this->downloadZip([
                $this->folder('docs'),
                $this->file('c.txt', 'other/place'),
                $this->file('root.txt', ''),
            ])
        );
    }

    public function test_sibling_folder_with_same_name_prefix_is_left_out(): void
    {
        $this->upload(['docs/a.txt' => 'aaa', 'docs2/b.txt' => 'bbb', 'docs.bak/c.txt' => 'ccc']);

        $this->assertSame(['docs/a.txt' => 'aaa'], $this->downloadZip([$this->folder('docs')]));
    }

    public function test_file_on_disk_that_is_not_indexed_is_still_included(): void
    {
        $this->upload(['docs/a.txt' => 'aaa']);
        Storage::disk('local')->put(CONTENT_SUBDIR . '/docs/manual/.hidden', 'hidden');
        Storage::disk('local')->makeDirectory(CONTENT_SUBDIR . '/docs/empty');

        $this->assertSame(
            ['docs/a.txt' => 'aaa', 'docs/manual/.hidden' => 'hidden'],
            $this->downloadZip([$this->folder('docs')])
        );
    }

    public function test_guest_download_of_a_shared_folder(): void
    {
        $this->upload(['clients/acme/a.txt' => 'aaa', 'clients/acme/sub/b.txt' => 'bbb']);
        $folder = $this->folder('acme', 'clients');
        $this->createShare([$folder], '', -1, 'acme')->assertSessionHas('status', true);
        $this->logout();

        $this->assertSame(
            ['acme/a.txt' => 'aaa', 'acme/sub/b.txt' => 'bbb'],
            $this->downloadZip([$folder], 'acme')
        );
    }

    public function test_guest_download_of_a_subfolder_inside_a_shared_folder(): void
    {
        $this->upload(['clients/acme/a.txt' => 'aaa', 'clients/acme/sub/deep/b.txt' => 'bbb']);
        $this->createShare([$this->folder('acme', 'clients')], '', -1, 'acme')->assertSessionHas('status', true);
        $sub = $this->folder('sub', 'clients/acme');
        $this->logout();

        $this->assertSame(['sub/deep/b.txt' => 'bbb'], $this->downloadZip([$sub], 'acme'));
    }

    public function test_storage_path_saved_with_trailing_slash(): void
    {
        $this->post(route('admin-config.update'), [
            '_token' => csrf_token(),
            'storage_path' => Storage::disk('local')->path('slashed') . '/',
        ])->assertSessionHas('status', true);
        $this->upload(['docs/a.txt' => 'aaa', 'docs/sub/b.txt' => 'bbb']);

        $this->assertSame(
            ['docs/a.txt' => 'aaa', 'docs/sub/b.txt' => 'bbb'],
            $this->downloadZip([$this->folder('docs')])
        );
    }

    public function test_symlinked_storage_admin_folder_download(): void
    {
        $this->useSymlinkedStorage();
        $this->upload(['docs/a.txt' => 'aaa', 'docs/sub/b.txt' => 'bbb']);

        $this->assertSame(
            ['docs/a.txt' => 'aaa', 'docs/sub/b.txt' => 'bbb'],
            $this->downloadZip([$this->folder('docs')])
        );
    }

    public function test_symlinked_storage_nested_folder_download(): void
    {
        $this->useSymlinkedStorage();
        $this->upload(['clients/acme/reports/q1.txt' => 'q1']);

        $this->assertSame(
            ['reports/q1.txt' => 'q1'],
            $this->downloadZip([$this->folder('reports', 'clients/acme')])
        );
    }

    public function test_symlinked_storage_guest_folder_download_does_not_reveal_server_path(): void
    {
        $this->useSymlinkedStorage();
        $this->upload(['clients/acme/a.txt' => 'aaa', 'clients/acme/sub/b.txt' => 'bbb']);
        $folder = $this->folder('acme', 'clients');
        $this->createShare([$folder], '', -1, 'acme')->assertSessionHas('status', true);
        $this->logout();

        $this->assertSame(
            ['acme/a.txt' => 'aaa', 'acme/sub/b.txt' => 'bbb'],
            $this->downloadZip([$folder], 'acme')
        );
    }

    public function test_symlinked_file_inside_folder_keeps_its_own_name(): void
    {
        $this->upload(['docs/a.txt' => 'aaa']);
        $docs = Storage::disk('local')->path(CONTENT_SUBDIR . '/docs');
        if (!@symlink($docs . '/a.txt', $docs . '/link.txt')) {
            $this->markTestSkipped('symlink() is not permitted on this host.');
        }

        $this->assertSame(
            ['docs/a.txt' => 'aaa', 'docs/link.txt' => 'aaa'],
            $this->downloadZip([$this->folder('docs')])
        );
    }

    /**
     * @param array<string, string> $files relative path => contents
     */
    private function upload(array $files): void
    {
        $uploads = [];
        foreach ($files as $name => $contents) {
            $uploads[] = UploadedFile::fake()->createWithContent($name, $contents);
        }
        $this->post(route('drive.upload'), ['_token' => csrf_token(), 'files' => $uploads, 'path' => ''])
            ->assertSessionHas('status', true);
    }

    private function folder(string $name, string $publicPath = ''): string
    {
        return LocalFile::where('filename', $name)
            ->where('public_path', $publicPath)
            ->where('is_dir', true)
            ->firstOrFail()->id;
    }

    private function file(string $name, string $publicPath): string
    {
        return LocalFile::where('filename', $name)
            ->where('public_path', $publicPath)
            ->where('is_dir', false)
            ->firstOrFail()->id;
    }

    private function useSymlinkedStorage(): void
    {
        $realDir = Storage::disk('local')->path('realstore');
        mkdir($realDir, 0777, true);
        $link = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . '/pd_zip_link_' . uniqid();
        if (!@symlink($realDir, $link)) {
            $this->markTestSkipped('symlink() is not permitted on this host.');
        }
        $this->storageLink = $link;

        $this->post(route('admin-config.update'), ['_token' => csrf_token(), 'storage_path' => $link])
            ->assertSessionHas('status', true);
    }

    /**
     * @param array<string> $ids
     * @return array<string, string> entry name => contents, sorted by name
     */
    private function downloadZip(array $ids, ?string $slug = null): array
    {
        $payload = ['_token' => csrf_token(), 'fileList' => $ids];
        if ($slug !== null) {
            $payload['slug'] = $slug;
        }
        $response = $this->post('/download-files', $payload);
        $response->assertOk();

        $archivePath = tempnam(sys_get_temp_dir(), 'download-zip-');
        $this->assertNotFalse($archivePath);
        file_put_contents($archivePath, $response->streamedContent());

        $archive = new ZipArchive();
        $this->assertTrue($archive->open($archivePath) === true);
        $entries = [];
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $entries[(string) $archive->getNameIndex($index)] = $archive->getFromIndex($index);
        }
        $archive->close();
        unlink($archivePath);
        ksort($entries);

        return $entries;
    }
}
