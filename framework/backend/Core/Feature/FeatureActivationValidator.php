<?php

declare(strict_types=1);

namespace Hilos\Core\Feature;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\StatusAgentDaemon;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Feature\Exception\IncompleteFeatureActivationException;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Topology\TopologyValidator;
use Hilos\Files\Image\ImagesAgent;
use Hilos\Files\Image\ImageVariant;
use Hilos\Files\Upload\AbstractUploadTarget;
use Hilos\Hilos;
use Hilos\Moderation\ModerationKindDirectory;
use Hilos\Status\Exception\StatusComponentDeclarationException;
use Hilos\Status\StatusAgent;
use Hilos\Pages\Users\AbstractHilosUserPage;
use Hilos\Pages\Moderation\AbstractHilosModerationPage;
use Hilos\Tables\Moderation\HilosModerationKindsTable;
use Hilos\Tables\Users\HilosUserPhotoBrowserTable;

/**
 * Validates that the features a project declared are the features it actually registered.
 *
 * The companion of {@see TopologyValidator}: that one asks whether the registries are
 * internally consistent, this one asks whether they agree with {@see Hilos::FEATURES}. It runs
 * at startup and refuses to boot on a gap, because the failure it is here to catch is a silent
 * one - a feature declared with its page never registered shows up as an empty admin screen or
 * a missing agent hours later, and reads as a bug rather than as a step somebody skipped.
 *
 * Both directions are checked. Forward, a declared feature must have everything it needs.
 * Backward, a feature's page or table registered while the feature is not declared is just as
 * broken: the registries then say the feature is on and the declaration says it is off, which
 * is exactly the half-flipped switch the declaration was introduced to remove.
 *
 * Constants and the static declarations they name are all it reads: the validator runs before
 * `$db` and `$rt` exist. Migrations deliberately stay out of it - they are applied as a separate
 * step, and gating startup on them would fail every process that starts before the migration run,
 * so the SQL tables a feature needs are checked by each project's own unit test instead.
 */
final class FeatureActivationValidator
{
    private const string FRAMEWORK_NAME_PREFIX = 'hilos_';

    /** Facade constant naming the moderation kind directory. */
    private const string MODERATION_KIND_DIRECTORY = 'MODERATION_KIND_DIRECTORY';

    /**
     * @param FeatureRegistry $registry Definitions to validate the declaration against
     */
    public function __construct(private readonly FeatureRegistry $registry)
    {
    }

    /**
     * Validates the feature declaration of a Hilos facade subclass.
     *
     * @param class-string<Hilos> $hilosClass Project facade class
     * @throws IncompleteFeatureActivationException When a declared feature is incomplete or an undeclared one is registered
     */
    public function validate(string $hilosClass): void
    {
        $errors = [];
        $declared = $this->declaredFeatures($hilosClass, $errors);
        $pages = $this->constantArray($hilosClass, 'PAGES');
        $groups = $this->constantArray($hilosClass, 'GROUPS');
        $agents = $this->constantArray($hilosClass, 'AGENTS');
        $tables = $this->constantArray($hilosClass, 'TABLES');
        $browserTables = $this->constantArray($hilosClass, 'BROWSER_TABLES');
        $pageTables = $this->constantArray($hilosClass, 'PAGE_TABLES');

        $described = [];
        foreach ($this->registry->all() as $definition) {
            $feature = $definition->feature();
            $described[] = $feature;

            if (in_array($feature, $declared, true)) {
                $this->validateDeclared(
                    $hilosClass,
                    $feature,
                    $definition->requirements(),
                    $declared,
                    $pages,
                    $groups,
                    $agents,
                    $tables,
                    $browserTables,
                    $pageTables,
                    $errors,
                );
                continue;
            }

            $this->validateUndeclared(
                $hilosClass,
                $feature,
                $definition->requirements(),
                $pages,
                $groups,
                $agents,
                $tables,
                $errors,
            );
        }

        foreach ($declared as $feature) {
            if (!in_array($feature, $described, true)) {
                $errors[] = $this->name($feature) . ' is declared but no feature definition describes it';
            }
        }

        $this->validateUploads(
            in_array(HilosFeature::UPLOADS, $declared, true),
            $this->constantArray($hilosClass, 'UPLOAD_TARGETS'),
            $hilosClass::uploadTargets(),
            $pages,
            $errors,
        );
        $this->validateImages(
            in_array(HilosFeature::IMAGES, $declared, true),
            $this->constantArray($hilosClass, 'IMAGE_VARIANTS'),
            $hilosClass::imageVariants(),
            $agents,
            $errors,
        );
        $this->validateProfilePhoto($declared, $pages, $tables, $browserTables, $pageTables, $errors);
        $this->validateModerationPage($declared, $pages, $tables, $browserTables, $pageTables, $errors);
        $this->validateModeration($hilosClass, $declared, $agents, $errors);
        $this->validateStatus($hilosClass, $declared, $agents, $errors);
        $this->validateContacts($declared, $agents, $errors);

        if ($errors !== []) {
            throw IncompleteFeatureActivationException::forErrors($hilosClass, $errors);
        }
    }

    /**
     * Reads the features a facade declared.
     *
     * Read through {@see Hilos::featuresOf()} because the declaration is a protected constant:
     * it is a statement the project makes to the framework, not API for callers, and only the
     * facade itself can read it off a named class. The validator is the one place that must,
     * since it validates a class before that class is the running one.
     *
     * @param class-string<Hilos> $hilosClass Project facade class
     * @param list<string> $errors Activation error accumulator
     * @return list<HilosFeature> Declared features, empty when the declaration is unusable
     */
    private function declaredFeatures(string $hilosClass, array &$errors): array
    {
        $features = [];
        foreach (Hilos::featuresOf($hilosClass) as $feature) {
            if (!$feature instanceof HilosFeature) {
                $errors[] = 'FEATURES must contain only ' . HilosFeature::class . ' cases';
                continue;
            }

            $features[] = $feature;
        }

        return $features;
    }

    /**
     * Validates that a declared feature has everything the project owes it.
     *
     * @param class-string<Hilos> $hilosClass Project facade class
     * @param HilosFeature $feature Declared feature
     * @param FeatureRequirements $requirements What the feature obliges the project to register
     * @param list<HilosFeature> $declared Every declared feature
     * @param array $pages Page registry
     * @param array $groups Group registry
     * @param array $agents Agent registry
     * @param array $tables Registered table registry
     * @param array $browserTables Browser-only table registry
     * @param array $pageTables Page table binding registry
     * @param list<string> $errors Activation error accumulator
     */
    private function validateDeclared(
        string $hilosClass,
        HilosFeature $feature,
        FeatureRequirements $requirements,
        array $declared,
        array $pages,
        array $groups,
        array $agents,
        array $tables,
        array $browserTables,
        array $pageTables,
        array &$errors,
    ): void {
        $name = $this->name($feature);

        foreach ($requirements->requiredPages as $pageClass) {
            if ($this->registeredExtending($pages, $pageClass) === null) {
                $errors[] = "{$name} is declared but no page in PAGES extends {$pageClass}";
            }
        }

        foreach ($requirements->requiredGroups as $groupClass) {
            if ($this->registeredExtending($groups, $groupClass) === null) {
                $errors[] = "{$name} is declared but no group in GROUPS extends {$groupClass}";
            }
        }

        // Both lists in one walk: what a feature needs of an agent is the same whether or not
        // it is the only one that needs it - the two differ in the check above, not here.
        foreach ([...$requirements->requiredAgents, ...$requirements->requiredSharedAgents] as $agentType) {
            $registryEntry = $agents[$agentType] ?? null;
            if ($registryEntry === null) {
                $errors[] = "{$name} is declared but agent {$agentType} is not registered in AGENTS";
                continue;
            }

            if (AgentRegistry::workerClass($registryEntry) === null || AgentRegistry::daemonClass($registryEntry) === null) {
                $errors[] = "{$name} is declared but AGENTS[{$agentType}] does not declare both a worker and a daemon class";
            }
        }

        foreach ($requirements->requiredTables as $tableClass) {
            if ($this->registeredExtending($tables, $tableClass) === null) {
                $errors[] = "{$name} is declared but no table in TABLES extends {$tableClass}";
            }
        }

        foreach ($requirements->requiredPageTables as $pageClass => $tableClasses) {
            foreach (is_array($tableClasses) ? $tableClasses : [$tableClasses] as $tableClass) {
                $this->validatePageTableBinding($name, $pageClass, $tableClass, $pages, $tables, $browserTables, $pageTables, $errors);
            }
        }

        if ($requirements->requiredCatalogConstant !== null
            && !$this->pointsAtProjectCatalog($hilosClass, $requirements->requiredCatalogConstant)
        ) {
            $errors[] = "{$name} is declared but {$requirements->requiredCatalogConstant} still holds the framework default";
        }

        $this->validateCatalogFragments($hilosClass, $name, $requirements, $errors);

        foreach ($requirements->requires as $required) {
            if (!in_array($required, $declared, true)) {
                $errors[] = "{$name} is declared but the {$this->name($required)} it is built on is not";
            }
        }
    }

    /**
     * Validates that an undeclared feature left no trace in the registries.
     *
     * Only the registries and catalog constants answer here. Migrations never do: the cluster
     * demo carries a historical `hilos_settings` migration without the settings feature, and
     * reading migrations would fail it for a table nobody uses.
     *
     * @param class-string<Hilos> $hilosClass Project facade class
     * @param HilosFeature $feature Undeclared feature
     * @param FeatureRequirements $requirements What the feature would oblige the project to register
     * @param array $pages Page registry
     * @param array $groups Group registry
     * @param array $agents Agent registry
     * @param array $tables Registered table registry
     * @param list<string> $errors Activation error accumulator
     */
    private function validateUndeclared(
        string $hilosClass,
        HilosFeature $feature,
        FeatureRequirements $requirements,
        array $pages,
        array $groups,
        array $agents,
        array $tables,
        array &$errors,
    ): void {
        $name = $this->name($feature);

        foreach ($requirements->requiredPages as $pageClass) {
            $registered = $this->registeredExtending($pages, $pageClass);
            if ($registered !== null) {
                $errors[] = "PAGES registers {$registered} but {$name} is not declared in FEATURES";
            }
        }

        foreach ($requirements->requiredGroups as $groupClass) {
            $registered = $this->registeredExtending($groups, $groupClass);
            if ($registered !== null) {
                $errors[] = "GROUPS registers {$registered} but {$name} is not declared in FEATURES";
            }
        }

        // Only the agents this feature OWNS are read backwards: a shared one says nothing
        // about the feature, and a project entitled to run it would be refused for doing so.
        foreach ($requirements->requiredAgents as $agentType) {
            if (array_key_exists($agentType, $agents)) {
                $errors[] = "AGENTS registers {$agentType} but {$name} is not declared in FEATURES";
            }
        }

        foreach ($requirements->requiredTables as $tableClass) {
            $registered = $this->registeredExtending($tables, $tableClass);
            if ($registered !== null) {
                $errors[] = "TABLES registers {$registered} but {$name} is not declared in FEATURES";
            }
        }

        if ($requirements->requiredCatalogConstant !== null
            && $this->pointsAtProjectCatalog($hilosClass, $requirements->requiredCatalogConstant)
        ) {
            $errors[] = "{$requirements->requiredCatalogConstant} points at a project catalog but {$name} is not declared in FEATURES";
        }
    }

    /**
     * Validates that the page a feature owns is bound to the table it reads.
     *
     * A binding on any page extending the required base satisfies the requirement: a project
     * registers one such page, and which key it registered it under is its own business. The
     * bound key is looked up among the registered tables and then among the browser-only ones,
     * because a framework table is either: the people list is a table the project extends, the
     * card of one person a browser table it registers as it is (HIL-1254).
     *
     * @param string $name Feature name for error messages
     * @param class-string<AbstractPage> $pageClass Framework page base class the binding belongs to
     * @param class-string $tableClass Framework table class or browser table class the page must be bound to
     * @param array $pages Page registry
     * @param array $tables Registered table registry
     * @param array $browserTables Browser-only table registry
     * @param array $pageTables Page table binding registry
     * @param list<string> $errors Activation error accumulator
     */
    private function validatePageTableBinding(
        string $name,
        string $pageClass,
        string $tableClass,
        array $pages,
        array $tables,
        array $browserTables,
        array $pageTables,
        array &$errors,
    ): void {
        foreach ($pages as $page => $registeredClass) {
            if (!is_string($page) || !is_string($registeredClass) || !is_a($registeredClass, $pageClass, true)) {
                continue;
            }

            $bindings = $pageTables[$page] ?? null;
            if (!is_array($bindings) || $bindings === []) {
                continue;
            }

            foreach (array_keys($bindings) as $table) {
                $boundClass = is_string($table) ? $tables[$table] ?? $browserTables[$table] ?? null : null;
                if (is_string($boundClass) && is_a($boundClass, $tableClass, true)) {
                    return;
                }
            }
        }

        $errors[] = "{$name} is declared but PAGE_TABLES binds no page extending {$pageClass} to {$tableClass}";
    }

    /**
     * Validates that the project folded a feature's settings-catalog fragments into its catalog.
     *
     * A framework fragment is woven in by hand, with `array_replace()` in the project's own
     * settings catalog, and a forgotten one used to be invisible: the keys simply never reached
     * the settings screen and every reader fell back to a default. The feature names the fragment
     * classes rather than the keys, so the set of keys stays declared in one place - the fragment.
     *
     * The rule is one-directional and by inclusion: the fragment's keys must be among the
     * catalog's. The catalog carries the project's own keys and the fragments of other features
     * besides, and a project remains free to name a key of its own whatever it likes - the
     * catalog is still the only truth about which keys exist.
     *
     * One error per fragment, not per key: what goes missing is a whole `array_replace()`
     * argument, and a fragment derived from a project registry legitimately contributes no keys
     * at all - an empty set is a subset of anything, so a project without delivery channels needs
     * no special case here. An exception out of `getCatalog()` is deliberately not caught: a
     * fragment that cannot build itself is a broken bootstrap, and swallowing it here would turn
     * that into the silent green this check exists to remove.
     *
     * @param class-string<Hilos> $hilosClass Project facade class
     * @param string $name Feature name for error messages
     * @param FeatureRequirements $requirements What the feature obliges the project to register
     * @param list<string> $errors Activation error accumulator
     */
    private function validateCatalogFragments(
        string $hilosClass,
        string $name,
        FeatureRequirements $requirements,
        array &$errors,
    ): void {
        if ($requirements->requiredCatalogFragments === []) {
            return;
        }

        $catalogClass = Hilos::catalogConstantOf($hilosClass, 'SETTINGS_CATALOG');
        if (!is_string($catalogClass) || !is_a($catalogClass, CatalogProviderInterface::class, true)) {
            $errors[] = "{$name} is declared but SETTINGS_CATALOG does not name a " . CatalogProviderInterface::class;

            return;
        }

        $catalogKeys = array_keys($catalogClass::getCatalog());
        foreach ($requirements->requiredCatalogFragments as $fragmentClass) {
            $missing = array_diff(array_keys($fragmentClass::getCatalog()), $catalogKeys);
            if ($missing !== []) {
                $errors[] = "{$name} is declared but {$catalogClass} does not fold in {$fragmentClass}: "
                    . implode(', ', $missing);
            }
        }
    }

    /**
     * Tells whether a catalog constant was pointed away from the framework default.
     *
     * The framework default is what "not activated" looks like for a catalog: an empty stub, an
     * empty registry base or null. Comparing against it rather than against emptiness keeps the
     * check honest for all three shapes at once, and a project that points the constant back at
     * the framework default really has switched the feature off.
     *
     * Both sides are read through {@see Hilos::catalogConstantOf()}: catalog constants are
     * protected, and a name no facade declares comes back null on both sides, so it compares
     * equal and reports as "the framework default" rather than throwing.
     *
     * @param class-string<Hilos> $hilosClass Project facade class
     * @param string $constant Catalog constant name
     * @return bool True when the project declared its own catalog
     */
    private function pointsAtProjectCatalog(string $hilosClass, string $constant): bool
    {
        return Hilos::catalogConstantOf($hilosClass, $constant)
            !== Hilos::catalogConstantOf(Hilos::class, $constant);
    }

    /**
     * Returns the first registered class that extends a framework base class.
     *
     * @param array $registry Registry whose values are class strings
     * @param string $baseClass Framework base class to look for
     * @return ?string Registered class extending the base, or null when none does
     */
    private function registeredExtending(array $registry, string $baseClass): ?string
    {
        foreach ($registry as $class) {
            if (is_string($class) && is_a($class, $baseClass, true)) {
                return $class;
            }
        }

        return null;
    }

    /**
     * Reads an array topology constant from a facade class.
     *
     * @param class-string<Hilos> $hilosClass Project facade class
     * @param string $constant Constant name
     * @return array Constant value, or an empty array when it is not an array
     */
    private function constantArray(string $hilosClass, string $constant): array
    {
        $value = constant("{$hilosClass}::{$constant}");

        return is_array($value) ? $value : [];
    }

    /**
     * Checks what HilosFeature::UPLOADS needs beyond an agent: its targets, and the frame to itself (HIL-135).
     *
     * The agent pair is judged with every feature through its requirements; what is peculiar to
     * uploads is judged here. The targets are declared in a facade registry of their own, which
     * no requirement names, and frame_binary is routed by type - a page that claims it and the
     * uploads agent cannot both receive it, so a project cannot hold both kinds of upload.
     *
     * @param bool $declared Whether the facade declares HilosFeature::UPLOADS
     * @param array<mixed> $projectTargets The facade's UPLOAD_TARGETS
     * @param array<mixed> $allTargets Project and framework targets
     * @param array<mixed> $pages The facade's PAGES
     * @param list<string> $errors Collected validation errors
     */
    private function validateUploads(bool $declared, array $projectTargets, array $allTargets, array $pages, array &$errors): void
    {
        $feature = $this->name(HilosFeature::UPLOADS);
        if (!$declared) {
            if ($projectTargets !== []) {
                $errors[] = "UPLOAD_TARGETS names targets, but {$feature} is not declared";
            }

            return;
        }

        if ($allTargets === []) {
            $errors[] = "{$feature} is declared but UPLOAD_TARGETS names no target";
        }

        foreach ($allTargets as $name => $class) {
            if (!is_string($name) || $name === '') {
                $errors[] = "{$feature} is declared but UPLOAD_TARGETS has a target without a name";
                continue;
            }
            if (!is_string($class) || !is_subclass_of($class, AbstractUploadTarget::class)) {
                $errors[] = "{$feature} is declared but UPLOAD_TARGETS[{$name}] is not a subclass of " . AbstractUploadTarget::class;
            }
            if (is_string($name) && array_key_exists($name, $projectTargets)
                && str_starts_with($name, self::FRAMEWORK_NAME_PREFIX)) {
                $errors[] = 'Names starting with ' . self::FRAMEWORK_NAME_PREFIX . ' are reserved for the framework: ' . $name;
            }
        }

        foreach ($pages as $pageName => $pageClass) {
            if (is_string($pageClass) && is_subclass_of($pageClass, AbstractPage::class)
                && array_key_exists(SignalTypeConstants::FRAME_BINARY, $pageClass::SIGNALS)) {
                $errors[] = "{$feature} is declared but page {$pageName} ({$pageClass}) routes "
                    . 'frame_binary: frame_binary is routed by type - a page upload and '
                    . "{$feature} cannot share a project";
            }
        }
    }

    /**
     * @param bool $declared Whether IMAGES is declared
     * @param array<mixed> $projectVariants Project variant catalog
     * @param array<mixed> $allVariants Project and framework variants
     * @param array<mixed> $agents Project agent registry
     * @param list<string> $errors Activation refusals collected together
     */
    private function validateImages(bool $declared, array $projectVariants, array $allVariants, array $agents, array &$errors): void
    {
        $feature = $this->name(HilosFeature::IMAGES);
        if (!$declared) {
            if ($projectVariants !== []) {
                $errors[] = "IMAGE_VARIANTS names variants, but {$feature} is not declared";
            }
            return;
        }
        if ($allVariants === []) {
            $errors[] = "{$feature} is declared but IMAGE_VARIANTS names no variant";
        }
        $formats = [];
        foreach ($allVariants as $name => $declaration) {
            if (array_key_exists($name, $projectVariants) && str_starts_with((string)$name, self::FRAMEWORK_NAME_PREFIX)) {
                $errors[] = 'Names starting with ' . self::FRAMEWORK_NAME_PREFIX . ' are reserved for the framework: ' . $name;
            }
            try {
                $formats[] = ImageVariant::fromDeclaration((string)$name, $declaration)->format;
            } catch (InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
            }
        }
        $entry = $agents[HilosAgentType::HILOS_IMAGES] ?? null;
        $class = is_array($entry) ? ($entry[AgentRegistryKey::WORKER] ?? null) : null;
        if (!is_string($class) || !is_a($class, ImagesAgent::class, true)) {
            $errors[] = "{$feature} is declared but its worker must be " . ImagesAgent::class . ' or a subclass';
            return;
        }
        $reason = $class::createEngine()->unusableReason($formats);
        if ($reason !== null) {
            $errors[] = "{$feature} is declared but the image engine cannot run: {$reason}";
        }
    }

    /**
     * @param list<HilosFeature> $declared Enabled features
     * @param array $pages Page registry
     * @param array $tables Server table registry
     * @param array $browserTables Browser table registry
     * @param array $pageTables Page table bindings
     * @param list<string> $errors Accumulated activation refusals
     */
    private function validateProfilePhoto(
        array $declared,
        array $pages,
        array $tables,
        array $browserTables,
        array $pageTables,
        array &$errors,
    ): void {
        if (
            in_array(HilosFeature::PROFILE_PHOTO, $declared, true)
            && in_array(HilosFeature::HILOS_USERS, $declared, true)
        ) {
            $this->validatePageTableBinding(
                $this->name(HilosFeature::PROFILE_PHOTO),
                AbstractHilosUserPage::class,
                HilosUserPhotoBrowserTable::class,
                $pages,
                $tables,
                $browserTables,
                $pageTables,
                $errors,
            );
        }
    }

    /**
     * @param list<HilosFeature> $declared Enabled features
     * @param array $pages Page registry
     * @param array $tables Server table registry
     * @param array $browserTables Browser table registry
     * @param array $pageTables Page table bindings
     * @param list<string> $errors Accumulated activation refusals
     */
    private function validateModerationPage(
        array $declared,
        array $pages,
        array $tables,
        array $browserTables,
        array $pageTables,
        array &$errors,
    ): void {
        $moderationPage = $this->registeredExtending($pages, AbstractHilosModerationPage::class);
        if ($moderationPage === null) {
            return;
        }

        if (!in_array(HilosFeature::MODERATION, $declared, true)) {
            $errors[] = "PAGES registers {$moderationPage} but {$this->name(HilosFeature::MODERATION)} is not declared in FEATURES";
            return;
        }

        $this->validatePageTableBinding(
            $this->name(HilosFeature::MODERATION),
            AbstractHilosModerationPage::class,
            HilosModerationKindsTable::class,
            $pages,
            $tables,
            $browserTables,
            $pageTables,
            $errors,
        );
    }

    /**
     * Checks the moderation kind directory a facade names and the agent each kind's verdict goes to (HIL-1623).
     *
     * Judged while HilosFeature::MODERATION is declared, and also whenever the facade points
     * MODERATION_KIND_DIRECTORY at a directory of its own: a project that wrote a declaration owes
     * a valid one before it takes the feature. The framework default with the feature off is left
     * alone, so a project without sign-in does not owe the people library the framework kinds
     * send their verdicts to.
     *
     * The directory and the profile photo flag are both read off the facade being checked, which
     * need not be the running one, and the class is checked before it is asked. The directory
     * refuses a bad declaration with one exception class, and that refusal joins the others
     * instead of escaping; a recipient is judged only on the kinds the directory hands out.
     *
     * @param class-string<Hilos> $hilosClass Project facade being checked
     * @param list<HilosFeature> $declared Enabled features
     * @param array $agents Agent registry
     * @param list<string> $errors Accumulated activation refusals
     */
    private function validateModeration(string $hilosClass, array $declared, array $agents, array &$errors): void
    {
        if (!in_array(HilosFeature::MODERATION, $declared, true)
            && !$this->pointsAtProjectCatalog($hilosClass, self::MODERATION_KIND_DIRECTORY)) {
            return;
        }
        $directory = Hilos::catalogConstantOf($hilosClass, self::MODERATION_KIND_DIRECTORY);
        if (!is_string($directory) || !class_exists($directory) || !is_a($directory, ModerationKindDirectory::class, true)) {
            $errors[] = self::MODERATION_KIND_DIRECTORY . ' names ' . (is_string($directory) ? $directory : get_debug_type($directory))
                . ', which is not ' . ModerationKindDirectory::class . ' or a subclass';
            return;
        }
        try {
            $kinds = $directory::all(in_array(HilosFeature::PROFILE_PHOTO, $declared, true));
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
            return;
        }
        foreach ($kinds as $key => $kind) {
            if (!array_key_exists($kind->verdictTo, $agents)) {
                $errors[] = "{$directory} sends moderation verdicts of {$key} to {$kind->verdictTo}, but AGENTS has no such agent";
            }
        }
    }

    /**
     * @param class-string<Hilos> $hilosClass Facade being checked without initializing DB or RT
     * @param list<HilosFeature> $declared Enabled features
     * @param array $agents Project agent registry
     * @param list<string> $errors Accumulated activation refusals
     */
    private function validateStatus(string $hilosClass, array $declared, array $agents, array &$errors): void
    {
        if (!in_array(HilosFeature::STATUS, $declared, true)) {
            return;
        }
        try {
            Hilos::statusComponentsOf($hilosClass);
        } catch (StatusComponentDeclarationException $e) {
            $errors[] = $e->getMessage();
        }
        $entry = $agents[HilosAgentType::HILOS_STATUS] ?? null;
        $worker = AgentRegistry::workerClass($entry);
        $daemon = AgentRegistry::daemonClass($entry);
        if ($worker !== StatusAgent::class || $daemon !== StatusAgentDaemon::class) {
            $errors[] = 'HilosFeature::STATUS requires the StatusAgent / StatusAgentDaemon pair';
        }
        if (AgentRegistry::scope($entry) !== AgentScope::CLUSTER
            || AgentRegistry::placement($entry) !== AgentPlacement::POLICY
            || AgentRegistry::requiresIndex($entry)
            || AgentRegistry::idleTimeout($entry) !== null
            || (is_array($entry) && array_key_exists(AgentRegistryKey::IDLE_TIMEOUT, $entry))) {
            $errors[] = 'HilosFeature::STATUS requires CLUSTER / POLICY, a non-indexed permanent owner without IDLE_TIMEOUT';
        }
    }

    /**
     * @param list<HilosFeature> $declared Enabled features
     * @param array $agents Project agent registry
     * @param list<string> $errors Accumulated activation refusals
     */
    private function validateContacts(array $declared, array $agents, array &$errors): void
    {
        if (!in_array(HilosFeature::CONTACTS, $declared, true)) {
            return;
        }
        $entry = $agents[HilosAgentType::HILOS_CONTACTS_LIBRARY] ?? null;
        $worker = AgentRegistry::workerClass($entry);
        $daemon = AgentRegistry::daemonClass($entry);
        if ($worker !== ContactsLibraryAgent::class || $daemon !== ContactsLibraryAgentDaemon::class) {
            $errors[] = 'HilosFeature::CONTACTS requires the ContactsLibraryAgent / ContactsLibraryAgentDaemon pair';
        }
        if (AgentRegistry::scope($entry) !== AgentScope::CLUSTER
            || AgentRegistry::placement($entry) !== AgentPlacement::POLICY
            || AgentRegistry::requiresIndex($entry)
            || AgentRegistry::idleTimeout($entry) !== null
            || (is_array($entry) && array_key_exists(AgentRegistryKey::IDLE_TIMEOUT, $entry))) {
            $errors[] = 'HilosFeature::CONTACTS requires CLUSTER / POLICY, a non-indexed permanent owner without IDLE_TIMEOUT';
        }
    }

    /**
     * Names a feature the way it is written in a project facade.
     *
     * @param HilosFeature $feature Feature to name
     * @return string Feature case as it appears in FEATURES
     */
    private function name(HilosFeature $feature): string
    {
        return 'HilosFeature::' . $feature->name;
    }
}
