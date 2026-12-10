<?php
namespace verbb\shippy\tests\Unit\Live;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use verbb\shippy\tests\Live\Support\Config;

class ConfigTest extends TestCase
{
    public function testEnvFilesAreParsed(): void
    {
        $values = Config::parseEnv("# Credentials\nA=1\nexport B = \"two words\"\nC='x=y'\n\nNOT A LINE\n");

        $this->assertSame(['A' => '1', 'B' => 'two words', 'C' => 'x=y'], $values);
    }

    public function testFoldersInsideTheRepositoryAreRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('outside the repository');

        Config::resolveDirectory(dirname(__DIR__, 2) . '/Live', dirname(__DIR__, 3));
    }

    public function testProfilesReportMissingSettingsAndKeepPublicSettingsReadable(): void
    {
        $profiles = Config::profiles([
            'RoyalMail' => [
                'api' => [
                    'mode' => 'production',
                    'settings' => ['clientId' => 'id-1234', 'clientSecret' => null, 'ratesType' => 'online', 'includeVat' => true],
                ],
            ],
        ]);

        $profile = $profiles[0];
        $this->assertSame('RoyalMail/api', $profile->id());
        $this->assertSame('verbb\\shippy\\carriers\\RoyalMail', $profile->class);
        $this->assertSame(['clientSecret'], $profile->missingSettings());
        $this->assertSame(['id-1234'], $profile->secrets);
        $this->assertFalse($profile->labelsAreSafe());
    }

    public function testUnknownModesAreRefused(): void
    {
        $this->expectException(RuntimeException::class);

        Config::profiles(['USPS' => ['live' => ['mode' => 'live']]]);
    }

    public function testConfigFunctionsReadTheEnvFile(): void
    {
        $directory = sys_get_temp_dir() . '/shippy-live-config-' . uniqid();
        mkdir($directory);
        file_put_contents("$directory/.env", "USPS_ID=abcd\n");
        file_put_contents("$directory/config.php", '<?php return static fn($env) => ["USPS" => ["sandbox" => ["settings" => ["clientId" => $env("USPS_ID"), "clientSecret" => $env("USPS_SECRET")]]]];');

        try {
            $profile = Config::load($directory)[0];
        } finally {
            unlink("$directory/.env");
            unlink("$directory/config.php");
            rmdir($directory);
        }

        $this->assertSame('abcd', $profile->settings['clientId']);
        $this->assertSame(['clientSecret'], $profile->missingSettings());
        $this->assertTrue($profile->labelsAreSafe());
    }
}
