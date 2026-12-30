<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;

/**
 * Interface texts the framework ships in English, Russian and Hebrew.
 *
 * A project adds its own texts, or its own wording of these keys, through the TRANSLATION_CATALOG
 * of its facade. A text declared here switches nothing on: it registers no page and no subscription.
 */
final class HilosTranslationCatalog implements CatalogProviderInterface
{
    public const string GROUP_LAYOUT = 'layout';
    public const string TAB_OVERVIEW = 'tab_overview';

    private const string WORD_SESSION = 'session';

    /**
     * @return array<string, array<string, mixed>> Declaration in the form TranslationCatalog::fromDeclarations() describes
     */
    public static function getCatalog(): array
    {
        return [
            TranslationKey::PAGES => [
                HilosPageConstants::HILOS_USERS => [
                    TranslationKey::TEXT => [
                        'en' => [
                            TranslationKey::LABEL => 'Users',
                            TranslationKey::BREADCRUMB => 'Users',
                            TranslationKey::LEAD => 'Application users and panel operators: presence, roles, and access.',
                        ],
                        'ru' => [
                            TranslationKey::LABEL => 'Пользователи',
                            TranslationKey::BREADCRUMB => 'Пользователи',
                            TranslationKey::LEAD => 'Пользователи приложения и операторы панели: присутствие, роли и доступ.',
                        ],
                        'he' => [
                            TranslationKey::LABEL => 'משתמשים',
                            TranslationKey::BREADCRUMB => 'משתמשים',
                            TranslationKey::LEAD => 'משתמשי האפליקציה ומפעילי לוח הניהול: נוכחות, תפקידים וגישה.',
                        ],
                    ],
                    TranslationKey::STRINGS => [
                        'search_placeholder' => [
                            TranslationKey::TEXT => [
                                'en' => 'Search users…',
                                'ru' => 'Поиск пользователей…',
                                'he' => 'חיפוש משתמשים…',
                            ],
                        ],
                    ],
                    TranslationKey::ENTITIES => [self::WORD_SESSION],
                ],
            ],
            TranslationKey::ENTITIES => [
                self::WORD_SESSION => [
                    'en' => [
                        TranslationKey::TITLE => 'Sessions',
                        TranslationKey::ONE => 'session',
                        TranslationKey::OTHER => 'sessions',
                    ],
                    'ru' => [
                        TranslationKey::TITLE => 'Сессии',
                        TranslationKey::ONE => 'сессия',
                        TranslationKey::FEW => 'сессии',
                        TranslationKey::MANY => 'сессий',
                    ],
                    'he' => [
                        TranslationKey::TITLE => 'הפעלות',
                        TranslationKey::ONE => 'הפעלה',
                        TranslationKey::TWO => 'הפעלות',
                        TranslationKey::OTHER => 'הפעלות',
                    ],
                ],
            ],
            TranslationKey::GROUPS => [
                self::GROUP_LAYOUT => [
                    TranslationKey::PURPOSE => 'Application shell: menu, themes, sign-out, connection state.',
                    TranslationKey::STRINGS => [
                        'menu_logout' => [
                            TranslationKey::TEXT => [
                                'en' => 'Sign out',
                                'ru' => 'Выйти',
                                'he' => 'התנתקות',
                            ],
                        ],
                        self::TAB_OVERVIEW => [
                            TranslationKey::TEXT => [
                                'en' => 'Overview',
                                'ru' => 'Обзор',
                                'he' => 'סקירה כללית',
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
