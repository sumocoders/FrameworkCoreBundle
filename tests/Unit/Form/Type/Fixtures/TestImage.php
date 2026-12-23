<?php

declare(strict_types=1);

namespace SumoCoders\FrameworkCoreBundle\Tests\Unit\Form\Type\Fixtures;

use SumoCoders\FrameworkCoreBundle\ValueObject\AbstractImage;

final class TestImage extends AbstractImage
{
    protected function getUploadDir(): string
    {
        return 'images';
    }
}
