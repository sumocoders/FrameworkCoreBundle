<?php

declare(strict_types=1);

namespace SumoCoders\tests\Unit\Command\Maintenance;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SumoCoders\FrameworkCoreBundle\Command\Maintenance\CreatePrForOutdatedDependenciesCommand;

final class CreatePrForOutdatedDependenciesCommandTest extends TestCase
{
    public function testSelectImportmapUpdatesKeepsStableSemverSafeUpdates(): void
    {
        $package = $this->package('axios', '1.21.0', '1.22.0', 'semver-safe-update');

        static::assertSame([$package], CreatePrForOutdatedDependenciesCommand::selectImportmapUpdates([$package]));
    }

    public function testSelectImportmapUpdatesSkipsUpdatesThatAreNotSemverSafe(): void
    {
        $package = $this->package('bootstrap', '4.6.2', '5.3.8', 'update-possible');

        static::assertSame([], CreatePrForOutdatedDependenciesCommand::selectImportmapUpdates([$package]));
    }

    #[DataProvider('preReleaseVersions')]
    public function testSelectImportmapUpdatesSkipsPreReleases(string $latest): void
    {
        $package = $this->package('@editorjs/paragraph', '2.11.9', $latest, 'semver-safe-update');

        static::assertSame([], CreatePrForOutdatedDependenciesCommand::selectImportmapUpdates([$package]));
    }

    /**
     * @return iterable<string,array{string}>
     */
    public static function preReleaseVersions(): iterable
    {
        yield 'release candidate' => ['2.11.10-rc.2'];
        yield 'beta' => ['2.12.0-beta.1'];
        yield 'alpha' => ['2.12.0-alpha'];
        yield 'canary' => ['2.12.0-canary.20261215'];
    }

    public function testSelectImportmapUpdatesReturnsAList(): void
    {
        $preRelease = $this->package('@editorjs/paragraph', '2.11.9', '2.11.10-rc.2', 'semver-safe-update');
        $stable = $this->package('axios', '1.21.0', '1.22.0', 'semver-safe-update');

        static::assertSame(
            [$stable],
            CreatePrForOutdatedDependenciesCommand::selectImportmapUpdates([$preRelease, $stable]),
        );
    }

    /**
     * @return array{name: string, current: string, latest: string, latest-status: string}
     */
    private function package(string $name, string $current, string $latest, string $status): array
    {
        return ['name' => $name, 'current' => $current, 'latest' => $latest, 'latest-status' => $status];
    }
}
