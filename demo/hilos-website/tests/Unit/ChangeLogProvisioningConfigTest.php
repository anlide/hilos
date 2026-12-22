<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Tests\Unit;

use Demo\HilosWebsite\Hilos;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the MariaDB change-log provisioning scripts, Compose mounts, and pre-activation feature state.
 */
final class ChangeLogProvisioningConfigTest extends TestCase
{
    private const string INIT_MOUNT = '- ./mysql/init-change-log.sh:/docker-entrypoint-initdb.d/init-change-log.sh:ro';

    private const string PROVISION_MOUNT = '- ./mysql/provision-change-log.sh:/usr/local/bin/provision-change-log.sh:ro';

    private const array COMPOSE_TARGETS = [
        'docker/docker-compose.local.yml' => 'hilos-website-mysql-local',
        'docker/docker-compose.prod.yml' => 'hilos-website-mysql-prod',
        'docker/docker-compose.test.yml' => 'hilos-website-mysql-test',
    ];

    public function testProvisioningScriptsExistAreExecutableAndMatchChangeLogNameRules(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $initPath = $projectRoot . '/docker/mysql/init-change-log.sh';
        $provisionPath = $projectRoot . '/docker/mysql/provision-change-log.sh';

        foreach ([$initPath, $provisionPath] as $path) {
            self::assertFileExists($path);
            self::assertTrue(is_executable($path), "Script must be executable: {$path}");
        }

        $initScript = file_get_contents($initPath);
        $provisionScript = file_get_contents($provisionPath);
        self::assertIsString($initScript);
        self::assertIsString($provisionScript);
        self::assertNotSame('', trim($initScript));
        self::assertNotSame('', trim($provisionScript));

        self::assertStringContainsString('exec /usr/local/bin/provision-change-log.sh', $initScript);
        self::assertStringContainsString("grep -Eq '^[A-Za-z0-9_%-]+$'", $provisionScript);
        self::assertStringContainsString('journal_database="${primary_database}-change-log"', $provisionScript);
        self::assertStringContainsString('if [ "${#journal_database}" -gt 64 ]; then', $provisionScript);
        self::assertStringContainsString("sed 's/[_%]/\\\\&/g'", $provisionScript);
        self::assertStringContainsString('CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci', $provisionScript);

        $expectedNames = [
            'hilos-demo-hilos-website' => 'hilos-demo-hilos-website-change-log',
            'hilos-demo-hilos-website-test' => 'hilos-demo-hilos-website-test-change-log',
        ];
        foreach ($expectedNames as $primary => $expectedDerived) {
            $derived = ChangeLogDatabase::name($primary);
            self::assertSame($expectedDerived, $derived);
            self::assertLessThanOrEqual(64, strlen($derived));
            self::assertMatchesRegularExpression('/\A[A-Za-z0-9_%-]+\z/', $derived);
        }
    }

    public function testComposeStacksMountChangeLogProvisioningScriptsReadOnly(): void
    {
        $projectRoot = dirname(__DIR__, 2);

        foreach (self::COMPOSE_TARGETS as $relativePath => $serviceName) {
            $volumes = $this->serviceVolumeLines($projectRoot . '/' . $relativePath, $serviceName);

            self::assertContains(
                self::INIT_MOUNT,
                $volumes,
                "{$relativePath}: {$serviceName} must mount init-change-log.sh read-only",
            );
            self::assertContains(
                self::PROVISION_MOUNT,
                $volumes,
                "{$relativePath}: {$serviceName} must mount provision-change-log.sh read-only",
            );
        }
    }

    public function testChangeLogFeatureRemainsDisabledUntilRuntimeActivation(): void
    {
        self::assertNotContains(HilosFeature::CHANGE_LOG, Hilos::features());
        self::assertFalse(Hilos::hasFeature(HilosFeature::CHANGE_LOG));
    }

    /**
     * Extracts trimmed volume list entries from a named service in a Compose file.
     *
     * @param string $composePath Absolute path to the Compose file
     * @param string $serviceName Target service key under services
     * @return list<string> Trimmed volume mount lines
     */
    private function serviceVolumeLines(string $composePath, string $serviceName): array
    {
        $content = file_get_contents($composePath);
        self::assertIsString($content, "Unreadable compose file: {$composePath}");

        $inServices = false;
        $inTargetService = false;
        $inVolumes = false;
        $volumes = [];

        foreach (explode("\n", $content) as $line) {
            if (trim($line) === 'services:') {
                $inServices = true;
                continue;
            }
            if ($line !== '' && !str_starts_with($line, ' ')) {
                $inServices = false;
                $inTargetService = false;
                $inVolumes = false;
                continue;
            }
            if (!$inServices) {
                continue;
            }
            if (preg_match('/^ {2}([A-Za-z0-9_.-]+):\s*$/', $line, $matches) === 1) {
                $inTargetService = $matches[1] === $serviceName;
                $inVolumes = false;
                continue;
            }
            if (!$inTargetService) {
                continue;
            }
            if (preg_match('/^ {4}([A-Za-z0-9_.-]+):/', $line, $matches) === 1) {
                $inVolumes = $matches[1] === 'volumes';
                continue;
            }
            if ($inVolumes) {
                $trimmed = trim($line);
                if ($trimmed !== '' && !str_starts_with($trimmed, '#')) {
                    $volumes[] = $trimmed;
                }
            }
        }

        return $volumes;
    }
}
