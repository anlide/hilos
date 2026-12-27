<?php

declare(strict_types=1);

namespace Hilos\I18n\Exception;

/** One or more reasons why the translation declarations could not be accepted. */
final class TranslationDeclarationException extends TranslationCatalogException
{
    /** @param non-empty-list<string> $errors Self-contained diagnostics: catalog, source, address and reason */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode("\n", $errors));
    }
}
