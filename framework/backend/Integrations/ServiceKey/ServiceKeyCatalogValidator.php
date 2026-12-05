<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Page\PageReach;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogProviderInterface;
use Hilos\Database\Pages\PageCatalogResolver;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Hilos;

/**
 * Validates service key declarations against the project's topology and env catalog.
 */
final class ServiceKeyCatalogValidator
{
    private const string SECTION_SERVICE_KEY_CATALOG = 'SERVICE_KEY_CATALOG';
    private const string SECTION_ENV_CATALOG = 'ENV_CATALOG';
    private const string SECTION_OAUTH_PROVIDER_DIRECTORY = 'OAUTH_PROVIDER_DIRECTORY';
    private const string SECTION_PAGE_CATALOG = 'PAGE_CATALOG';

    /**
     * @param class-string<Hilos> $hilosClass Project facade class
     * @return list<string> Declaration errors collected before runtime is mounted
     */
    public function errors(string $hilosClass): array
    {
        /** @var class-string<CatalogProviderInterface> $envCatalogClass */
        $envCatalogClass = Hilos::catalogConstantOf($hilosClass, self::SECTION_ENV_CATALOG);
        $envCatalog = $envCatalogClass::getCatalog();
        $errors = [];

        $this->validateServiceKeyEntries($hilosClass, $envCatalog, $errors);
        $this->validateOAuthSecrets($hilosClass, $envCatalog, $errors);

        return $errors;
    }

    /**
     * @param class-string<Hilos> $hilosClass Project facade class
     * @param array<string, array<string, mixed>> $envCatalog Merged project env declarations
     * @param list<string> $errors Validation error accumulator
     */
    private function validateServiceKeyEntries(string $hilosClass, array $envCatalog, array &$errors): void
    {
        $provider = Hilos::catalogConstantOf($hilosClass, self::SECTION_SERVICE_KEY_CATALOG);
        if (!is_string($provider) || !class_exists($provider) || !is_subclass_of($provider, CatalogProviderInterface::class)) {
            $providerName = is_string($provider) ? $provider : get_debug_type($provider);
            $errors[] = self::SECTION_SERVICE_KEY_CATALOG . " class {$providerName} must implement CatalogProviderInterface";
            return;
        }

        $frameworkEntries = ServiceKeyCatalogStub::getCatalog();
        foreach ($provider::getCatalog() as $envKey => $entry) {
            $path = self::SECTION_SERVICE_KEY_CATALOG . "[{$envKey}]";
            $entry = is_array($entry) ? $entry : [];
            $this->validateServiceKeyEntry($entry, isset($frameworkEntries[$envKey]), $path, $errors);
            $page = $entry[ServiceKeyCatalogConstants::ENTRY_PAGE] ?? null;
            if ($page !== null) {
                $this->validateSectionPage($hilosClass, $page, $path, $errors);
            }
            $this->validateEnvKey($envCatalog, (string)$envKey, "{$path}: env variable", $errors);
        }
    }

    /**
     * @param array<string, mixed> $entry Service key declaration
     * @param bool $requiresUse Whether the framework declares this key
     * @param string $path Catalog entry name used in diagnostics
     * @param list<string> $errors Validation error accumulator
     */
    private function validateServiceKeyEntry(array $entry, bool $requiresUse, string $path, array &$errors): void
    {
        $label = $entry[ServiceKeyCatalogConstants::ENTRY_LABEL] ?? null;
        $service = $entry[ServiceKeyCatalogConstants::ENTRY_SERVICE] ?? null;
        if (!is_string($label) || trim($label) === '' || !is_string($service) || trim($service) === '') {
            $errors[] = "{$path} must carry a non-empty label and service";
        }

        $use = $entry[ServiceKeyCatalogConstants::ENTRY_USE] ?? null;
        $page = $entry[ServiceKeyCatalogConstants::ENTRY_PAGE] ?? null;
        if (($requiresUse || $use !== null) && !$use instanceof ServiceKeyUse) {
            $errors[] = "{$path} use must be a ServiceKeyUse case";
        }
        if ($use !== null && $page !== null) {
            $errors[] = "{$path} declares both use and page";
        }
    }

    /**
     * Checks that the project serves the page for navigation and gives it a catalog label.
     * The project owns opening the page by key alone. Resolving a link requires values for its route slots.
     *
     * @param class-string<Hilos> $hilosClass Project facade class
     * @param mixed $page Declared project section page
     * @param string $path Catalog entry name used in diagnostics
     * @param list<string> $errors Validation error accumulator
     */
    private function validateSectionPage(string $hilosClass, mixed $page, string $path, array &$errors): void
    {
        if (!is_string($page) || !isset($hilosClass::getPageRoutes()[$page])) {
            $pageName = is_string($page) ? $page : get_debug_type($page);
            $errors[] = "{$path} names page {$pageName} the project does not serve";
            return;
        }

        $pageClass = $hilosClass::PAGES[$page];
        if ($pageClass::REACH === PageReach::ACTION_HOST) {
            $errors[] = "{$path} names page {$page} that only hosts actions";
            return;
        }

        $provider = Hilos::catalogConstantOf($hilosClass, self::SECTION_PAGE_CATALOG);
        if (!is_string($provider) || !is_subclass_of($provider, PageCatalogProviderInterface::class)) {
            return; // Topology validation already diagnoses the invalid page catalog provider.
        }
        $catalog = PageCatalogResolver::catalogOf($provider);
        $entry = $catalog[$page] ?? null;
        $label = is_array($entry) ? ($entry[PageCatalogConstants::CATALOG_ENTRY_LABEL] ?? null) : null;
        if (!is_string($label) || trim($label) === '') {
            $errors[] = "{$path} names page {$page} that has no label in " . self::SECTION_PAGE_CATALOG;
        }
    }

    /**
     * @param class-string<Hilos> $hilosClass Project facade class
     * @param array<string, array<string, mixed>> $envCatalog Merged project env declarations
     * @param list<string> $errors Validation error accumulator
     */
    private function validateOAuthSecrets(string $hilosClass, array $envCatalog, array &$errors): void
    {
        /** @var class-string<OAuthProviderDirectory> $directoryClass */
        $directoryClass = Hilos::catalogConstantOf($hilosClass, self::SECTION_OAUTH_PROVIDER_DIRECTORY);
        try {
            $providers = $directoryClass::all();
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
            return;
        }

        foreach ($providers as $key => $descriptor) {
            $envKey = OAuthServiceKeys::secretEnvKeyName($descriptor);
            if ($envKey !== null) {
                $this->validateEnvKey(
                    $envCatalog,
                    $envKey,
                    self::SECTION_OAUTH_PROVIDER_DIRECTORY . "[{$key}]: client secret env variable",
                    $errors,
                );
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>> $envCatalog Merged project env declarations
     * @param string $envKey Env variable name used by the key
     * @param string $subject Catalog entry and field named in diagnostics
     * @param list<string> $errors Validation error accumulator
     */
    private function validateEnvKey(array $envCatalog, string $envKey, string $subject, array &$errors): void
    {
        $entry = $envCatalog[$envKey] ?? null;
        if ($entry === null) {
            $errors[] = "{$subject} is not in " . self::SECTION_ENV_CATALOG;
            return;
        }
        if (!is_array($entry)) {
            $errors[] = "{$subject} must have an array declaration in " . self::SECTION_ENV_CATALOG;
            return;
        }
        if (($entry[EnvCatalogConstants::CATALOG_ENTRY_SENSITIVE] ?? null) !== true) {
            $errors[] = "{$subject} must be declared sensitive";
        }
        if (($entry[EnvCatalogConstants::CATALOG_ENTRY_PER_NODE] ?? null) === true) {
            $errors[] = "{$subject} must not be " . EnvCatalogConstants::CATALOG_ENTRY_PER_NODE . ': service keys are shared across nodes';
        }
        if (($entry[EnvCatalogConstants::CATALOG_ENTRY_TYPE] ?? null) !== EnvCatalogConstants::TYPE_STRING) {
            $errors[] = "{$subject} " . EnvCatalogConstants::CATALOG_ENTRY_TYPE . ' must be ' . EnvCatalogConstants::TYPE_STRING;
        }

        $defaultField = EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE;
        $missingField = EnvCatalogConstants::CATALOG_ENTRY_THROW_IF_MISSING;
        if (!array_key_exists($defaultField, $entry)) {
            if (array_key_exists($missingField, $entry) && $entry[$missingField] !== false) {
                $errors[] = "{$subject} {$missingField} must be false when {$defaultField} is omitted";
            }
        } elseif ($entry[$defaultField] === null) {
            $errors[] = "{$subject} {$defaultField} must be omitted or an empty string";
        } elseif ($entry[$defaultField] !== '') {
            $errors[] = "{$subject} must carry no default value: a key to an outside service is kept in env or set in Integrations";
        }
    }
}
