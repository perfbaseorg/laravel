<?php

namespace Tests;

use Composer\InstalledVersions;
use Perfbase\Laravel\Support\PackageVersion;
use PHPUnit\Framework\TestCase;

class PackageVersionTest extends TestCase
{
    /** @var array<mixed> */
    private array $installed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installed = InstalledVersions::getRawData();
    }

    protected function tearDown(): void
    {
        InstalledVersions::reload($this->installed);
        parent::tearDown();
    }

    /**
     * @param array<string, array<string, mixed>> $versions
     */
    private function install(array $versions): void
    {
        $installed = $this->installed;
        $installed['versions'] = $versions;
        InstalledVersions::reload($installed);
    }

    public function testItIsTheReleaseThatComposerInstalled(): void
    {
        foreach (['v1.8.0' => '1.8.0', '1.8.0' => '1.8.0', 'dev-main' => 'dev-main'] as $installed => $expected) {
            $this->install(['perfbase/example' => ['pretty_version' => $installed, 'dev_requirement' => false]]);
            $this->assertSame($expected, PackageVersion::of('perfbase/example'));
        }
    }

    public function testItKnowsThisPackage(): void
    {
        $this->assertNotSame('unknown', PackageVersion::current());
    }

    public function testItNeverThrows(): void
    {
        $this->install(['perfbase/example' => ['dev_requirement' => false]]);
        $this->assertSame('unknown', PackageVersion::of('perfbase/example'));
        $this->assertSame('unknown', PackageVersion::of('perfbase/not-installed'));
    }
}
