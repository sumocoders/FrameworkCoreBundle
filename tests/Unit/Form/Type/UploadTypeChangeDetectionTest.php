<?php

declare(strict_types=1);

namespace SumoCoders\tests\Unit\Form\Type;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SumoCoders\FrameworkCoreBundle\Form\Type\FileType;
use SumoCoders\FrameworkCoreBundle\Form\Type\ImageType;
use SumoCoders\FrameworkCoreBundle\Tests\Unit\Form\Type\Fixtures\TestFile;
use SumoCoders\FrameworkCoreBundle\Tests\Unit\Form\Type\Fixtures\TestImage;
use SumoCoders\FrameworkCoreBundle\ValueObject\AbstractFile;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validation;

/**
 * Doctrine ORM 3.8+ compares the database value of the original and the current value object.
 * The form must leave the original intact and name a new upload before the flush.
 */
final class UploadTypeChangeDetectionTest extends TestCase
{
    private string $uploadedFilePath;

    protected function setUp(): void
    {
        $this->uploadedFilePath = (string) tempnam(sys_get_temp_dir(), 'upload');
        // A 1x1 GIF, so guessExtension() has real content to work with
        file_put_contents(
            $this->uploadedFilePath,
            (string) base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true),
        );
    }

    protected function tearDown(): void
    {
        if (is_file($this->uploadedFilePath)) {
            unlink($this->uploadedFilePath);
        }
    }

    /** @return iterable<string, array{class-string, array<string, mixed>, class-string<AbstractFile>}> */
    public static function uploadTypes(): iterable
    {
        yield 'image' => [ImageType::class, ['image_class' => TestImage::class], TestImage::class];
        yield 'file' => [FileType::class, ['file_class' => TestFile::class], TestFile::class];
    }

    /**
     * @param class-string $type
     * @param array<string, mixed> $options
     * @param class-string<AbstractFile> $valueClass
     */
    #[DataProvider('uploadTypes')]
    public function testReplacingAFileKeepsTheOriginalIntact(string $type, array $options, string $valueClass): void
    {
        $original = $valueClass::fromString('current.gif');
        static::assertNotNull($original);
        $form = $this->createFormFactory()->create($type, $original, $options + ['help' => null]);

        $form->submit(['file' => $this->createUploadedFile(), 'remove' => false]);

        static::assertSame('current.gif', $original->getFileName());
        $submitted = $form->getData();
        static::assertInstanceOf($valueClass, $submitted);
        static::assertNotSame($original, $submitted);
        static::assertTrue($submitted->hasFile());
        static::assertNotNull($submitted->getFileName());
        static::assertNotSame('current.gif', $submitted->getFileName());
    }

    /**
     * @param class-string $type
     * @param array<string, mixed> $options
     * @param class-string<AbstractFile> $valueClass
     */
    #[DataProvider('uploadTypes')]
    public function testRemovingAFileKeepsTheOriginalIntact(string $type, array $options, string $valueClass): void
    {
        $original = $valueClass::fromString('current.gif');
        static::assertNotNull($original);
        $form = $this->createFormFactory()->create($type, $original, $options + ['help' => null]);

        $form->submit(['file' => null, 'remove' => true]);

        static::assertSame('current.gif', $original->getFileName());
        $submitted = $form->getData();
        static::assertInstanceOf($valueClass, $submitted);
        static::assertTrue($submitted->isPendingDeletion());
    }

    /**
     * @param class-string $type
     * @param array<string, mixed> $options
     * @param class-string<AbstractFile> $valueClass
     */
    #[DataProvider('uploadTypes')]
    public function testUploadingOntoAnEmptyValueNamesTheFile(string $type, array $options, string $valueClass): void
    {
        $form = $this->createFormFactory()->create($type, null, $options + ['help' => null]);

        $form->submit(['file' => $this->createUploadedFile()]);

        $submitted = $form->getData();
        static::assertInstanceOf($valueClass, $submitted);
        static::assertTrue($submitted->hasFile());
        static::assertNotNull($submitted->getFileName());
    }

    private function createFormFactory(): FormFactoryInterface
    {
        return Forms::createFormFactoryBuilder()
            ->addExtension(new HttpFoundationExtension())
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory();
    }

    private function createUploadedFile(): UploadedFile
    {
        return new UploadedFile($this->uploadedFilePath, 'new.gif', 'image/gif', null, true);
    }
}
