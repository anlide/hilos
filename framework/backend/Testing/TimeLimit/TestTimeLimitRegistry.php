<?php

declare(strict_types=1);

namespace Hilos\Testing\TimeLimit;

use Hilos\Fs\Exception\FileNotFoundException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\FsPath;
use JsonException;
use stdClass;
use UnexpectedValueException;

/** Per-method overrides indexed by Composer package name and exact PHPUnit event ID. */
final class TestTimeLimitRegistry
{
    public const int DEFAULT_SECONDS = 60;
    public const int STEP_SECONDS = 15;

    private const int FIRST_OVERRIDE_SECONDS = self::DEFAULT_SECONDS + self::STEP_SECONDS;
    private const int MAX_SECONDS = 300;
    private const int ROW_FIELD_COUNT = 3;
    private const string FRAMEWORK_TESTS = __DIR__ . '/../../../tests';
    private const string CONFIGURATION_FILENAME = 'phpunit.xml';
    private const string REGISTRY_FILENAME = 'phpunit-time-limits.json';
    private const string COMPOSER_FILENAME = 'composer.json';

    /**
     * @param array<array-key, array<array-key, int>> $limits Seconds indexed by project and test
     */
    private function __construct(private readonly array $limits)
    {
    }

    /**
     * Loads the canonical snapshot once per configured PHPUnit process.
     *
     * @param string|null $configurationFile XML path from PHPUnit or null for a run without XML
     * @return self Registry for the run, empty when XML is absent
     * @throws UnexpectedValueException If the canonical snapshot cannot be read or is invalid
     */
    public static function forConfiguration(?string $configurationFile): self
    {
        if ($configurationFile === null) {
            return new self([]);
        }

        static $registry = null;
        return $registry ??= self::fromFile(self::FRAMEWORK_TESTS . '/' . self::REGISTRY_FILENAME);
    }

    /**
     * @param string|null $configurationFile Canonical XML path from PHPUnit or null for a run without XML
     * @return string|null Composer package name or null when XML is absent
     * @throws UnexpectedValueException If the Composer manifest cannot supply the project name
     */
    public static function projectForConfiguration(?string $configurationFile): ?string
    {
        if ($configurationFile === null) {
            return null;
        }

        $frameworkConfiguration = realpath(self::FRAMEWORK_TESTS . '/' . self::CONFIGURATION_FILENAME);
        $projectRoot = dirname($configurationFile, $configurationFile === $frameworkConfiguration ? 3 : 2);
        $manifestPath = $projectRoot . '/' . self::COMPOSER_FILENAME;
        $manifest = self::readJson($manifestPath);
        $name = $manifest instanceof stdClass ? ($manifest->name ?? null) : null;
        if (!is_string($name) || trim($name) === '') {
            throw new UnexpectedValueException("PHPUnit project manifest {$manifestPath} requires a Composer package name.");
        }

        return $name;
    }

    /**
     * @param string $path File containing one registry snapshot
     * @return self Validated registry in project and test order
     * @throws UnexpectedValueException If the snapshot cannot be read or violates the registry format
     */
    public static function fromFile(string $path): self
    {
        $rows = self::readJson($path);
        if (!is_array($rows)) {
            throw new UnexpectedValueException("PHPUnit time limit registry {$path} must be a JSON list.");
        }

        $limits = [];
        $previous = null;
        foreach ($rows as $index => $row) {
            $location = $path . ' row ' . ($index + 1);
            if (!$row instanceof stdClass || count((array) $row) !== self::ROW_FIELD_COUNT) {
                throw new UnexpectedValueException("PHPUnit time limit registry {$location} requires project, test and seconds.");
            }

            $project = $row->project ?? null;
            $testId = $row->test ?? null;
            $seconds = $row->seconds ?? null;
            if (!is_string($project) || trim($project) === '' || !is_string($testId) || trim($testId) === '') {
                throw new UnexpectedValueException("PHPUnit time limit registry {$location} requires nonempty project and test strings.");
            }
            if (!is_int($seconds) || $seconds < self::FIRST_OVERRIDE_SECONDS
                || $seconds > self::MAX_SECONDS || ($seconds - self::DEFAULT_SECONDS) % self::STEP_SECONDS !== 0
            ) {
                throw new UnexpectedValueException(sprintf(
                    'PHPUnit time limit registry %s requires integer seconds from %d to %d in steps of %d.',
                    $location,
                    self::FIRST_OVERRIDE_SECONDS,
                    self::MAX_SECONDS,
                    self::STEP_SECONDS,
                ));
            }
            if (isset($limits[$project][$testId])) {
                throw new UnexpectedValueException("PHPUnit time limit registry {$location} duplicates {$project} {$testId}.");
            }
            if ($previous !== null && (strcmp($project, $previous->project) < 0
                || ($project === $previous->project && strcmp($testId, $previous->test) < 0))
            ) {
                throw new UnexpectedValueException("PHPUnit time limit registry {$location} is out of project and test order.");
            }

            $limits[$project][$testId] = $seconds;
            $previous = $row;
        }

        return new self($limits);
    }

    /**
     * @param string|null $project Composer package name or null for a run without XML
     * @param string $testId Full PHPUnit event ID including any dataset suffix
     * @return int Override in seconds or the method default
     */
    public function secondsFor(?string $project, string $testId): int
    {
        return $project === null ? self::DEFAULT_SECONDS : ($this->limits[$project][$testId] ?? self::DEFAULT_SECONDS);
    }

    /**
     * @return array<array-key, array<array-key, int>> Overrides indexed by project and test
     */
    public function limits(): array
    {
        return $this->limits;
    }

    /**
     * @param string $path JSON configuration file
     * @return mixed Decoded JSON with objects distinct from lists
     * @throws UnexpectedValueException If the file cannot be read or parsed
     */
    private static function readJson(string $path): mixed
    {
        try {
            return json_decode(FsPath::read($path), flags: JSON_THROW_ON_ERROR);
        } catch (FileNotFoundException | FileReadException | JsonException $exception) {
            throw new UnexpectedValueException(
                "Cannot load PHPUnit time limit configuration {$path}. " . $exception->getMessage(),
                previous: $exception,
            );
        }
    }
}
