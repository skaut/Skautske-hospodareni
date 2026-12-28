<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Services\Common;

use App\Model\Common\Exception\InvalidScanFile;
use App\Model\Common\FileNotFound;
use App\Model\Common\FilePath;
use Codeception\Test\Unit;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Nette\Utils\FileSystem as FileSystemUtil;
use Nette\Utils\Image;

use function uniqid;

final class FlysystemScanStorageTest extends Unit
{
    private const FILE_PATH_PREFIX = 'test';

    private string $directory;

    private FlysystemScanStorage $storage;

    protected function _before(): void
    {
        $this->directory = __DIR__.'/../../../../../temp/cache/'.uniqid(self::class, true);
        $this->storage = new FlysystemScanStorage(new Filesystem(new LocalFilesystemAdapter($this->directory)));
    }

    protected function _after(): void
    {
        FileSystemUtil::delete($this->directory);
    }

    public function testSaveFile(): void
    {
        $contents = Image::fromBlank(1, 1)->toString();

        $filepath = $this->getFilePath('foo');
        $this->storage->save($filepath, $contents);

        $this->assertSame(
            $contents,
            FileSystemUtil::read($this->directory.'/'.$filepath->getPath()),
        );
    }

    public function testSaveFileWithRepeatedDotsInOriginalFilename(): void
    {
        $contents = Image::fromBlank(1, 1)->toString(Image::JPEG);

        $filepath = $this->getFilePath('action-26.4..jpg');
        $this->storage->save($filepath, $contents);

        $this->assertFileExists($this->directory.'/'.$filepath->getPath());
    }

    public function testGetThrowsExceptionIfFileDoesNotExist(): void
    {
        $this->expectException(FileNotFound::class);

        $this->storage->get($this->getFilePath('unknown-file.jpg'));
    }

    public function testDeleteRemovesFile(): void
    {
        // Each generated path is unique, so saving, deleting and checking must share one.
        $filepath = $this->getFilePath('foo');
        $this->storage->save($filepath, Image::fromBlank(1, 1)->toString());
        $this->assertFileExists($this->directory.'/'.$filepath->getPath());

        $this->storage->delete($filepath);

        $this->assertFileDoesNotExist($this->directory.'/'.$filepath->getPath());
    }

    public function testDeleteWithNonexistentFileDoesNothing(): void
    {
        $this->storage->delete($this->getFilePath('unknown-file.jpg'));
    }

    public function testGetReturnsCorrectFile(): void
    {
        $contents = Image::fromBlank(1, 1)->toString();
        $filename = 'foo.jpg';
        $filepath = $this->getFilePath($filename);
        $this->storage->save($filepath, $contents);

        $file = $this->storage->get($filepath);

        $this->assertSame($filename, $file->getOriginalFileName());
        $this->assertSame($filepath->getPath(), $file->getPath());
        $this->assertStringEndsWith($filename, $file->getPath());
        $this->assertSame($contents, (string) $file->getContents());
    }

    /** @dataProvider dataInvalidContents */
    public function testCannotSaveFileWithInvalidMimeType(string $contents): void
    {
        $this->expectException(InvalidScanFile::class);

        $this->storage->save($this->getFilePath('foo'), $contents);
    }

    /** @return string[][] */
    public function dataInvalidContents(): array
    {
        return [
            [Image::fromBlank(1, 1)->toString(Image::GIF)],
            [''],
        ];
    }

    private function getFilePath(string $fileName): FilePath
    {
        return FilePath::generate(self::FILE_PATH_PREFIX, $fileName);
    }
}
