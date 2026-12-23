<?php

declare(strict_types=1);

namespace SumoCoders\FrameworkCoreBundle\Tests\Unit\Form\Type\Fixtures;

use SumoCoders\FrameworkCoreBundle\ValueObject\AbstractFile;

final class TestFile extends AbstractFile
{
    protected function getUploadDir(): string
    {
        return 'files';
    }
}
