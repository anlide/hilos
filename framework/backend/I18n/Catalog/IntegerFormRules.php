<?php

declare(strict_types=1);

namespace Hilos\I18n\Catalog;

// Generated from Unicode CLDR 48.2.0 (framework/tests/Fixtures/I18n/plurals.json).
// Regenerate with node framework/frontend/core/bin/generateIntegerForms.mjs.
final class IntegerFormRules
{
    private const string CATEGORIES = 'categories';
    private const string CONDITIONS = 'conditions';
    private const string FALLBACK = 'fallback';

    private const array GROUP_BY_TAG = [
        'af' => 0,
        'an' => 0,
        'asa' => 0,
        'ast' => 0,
        'az' => 0,
        'bal' => 0,
        'bem' => 0,
        'bez' => 0,
        'bg' => 0,
        'brx' => 0,
        'ca' => 0,
        'ce' => 0,
        'cgg' => 0,
        'chr' => 0,
        'ckb' => 0,
        'da' => 0,
        'de' => 0,
        'dv' => 0,
        'ee' => 0,
        'el' => 0,
        'en' => 0,
        'eo' => 0,
        'es' => 0,
        'et' => 0,
        'eu' => 0,
        'fi' => 0,
        'fo' => 0,
        'fur' => 0,
        'fy' => 0,
        'gl' => 0,
        'gsw' => 0,
        'ha' => 0,
        'haw' => 0,
        'hu' => 0,
        'ia' => 0,
        'ie' => 0,
        'io' => 0,
        'it' => 0,
        'jgo' => 0,
        'jmc' => 0,
        'ka' => 0,
        'kaj' => 0,
        'kcg' => 0,
        'kk' => 0,
        'kkj' => 0,
        'kl' => 0,
        'ks' => 0,
        'ksb' => 0,
        'ku' => 0,
        'ky' => 0,
        'lb' => 0,
        'lg' => 0,
        'lij' => 0,
        'lld' => 0,
        'mas' => 0,
        'mgo' => 0,
        'ml' => 0,
        'mn' => 0,
        'mr' => 0,
        'nah' => 0,
        'nb' => 0,
        'nd' => 0,
        'ne' => 0,
        'nl' => 0,
        'nn' => 0,
        'nnh' => 0,
        'no' => 0,
        'nr' => 0,
        'ny' => 0,
        'nyn' => 0,
        'om' => 0,
        'or' => 0,
        'os' => 0,
        'pap' => 0,
        'ps' => 0,
        'pt-PT' => 0,
        'rm' => 0,
        'rof' => 0,
        'rwk' => 0,
        'saq' => 0,
        'sc' => 0,
        'scn' => 0,
        'sd' => 0,
        'sdh' => 0,
        'seh' => 0,
        'sn' => 0,
        'so' => 0,
        'sq' => 0,
        'ss' => 0,
        'ssy' => 0,
        'st' => 0,
        'sv' => 0,
        'sw' => 0,
        'syr' => 0,
        'ta' => 0,
        'te' => 0,
        'teo' => 0,
        'tig' => 0,
        'tk' => 0,
        'tn' => 0,
        'tr' => 0,
        'ts' => 0,
        'ug' => 0,
        'ur' => 0,
        'uz' => 0,
        've' => 0,
        'vec' => 0,
        'vo' => 0,
        'vun' => 0,
        'wae' => 0,
        'xh' => 0,
        'xog' => 0,
        'yi' => 0,
        'ak' => 1,
        'am' => 1,
        'as' => 1,
        'bho' => 1,
        'bn' => 1,
        'csw' => 1,
        'doi' => 1,
        'fa' => 1,
        'ff' => 1,
        'fr' => 1,
        'gu' => 1,
        'guw' => 1,
        'hi' => 1,
        'hy' => 1,
        'kab' => 1,
        'kn' => 1,
        'kok' => 1,
        'ln' => 1,
        'mg' => 1,
        'nso' => 1,
        'pa' => 1,
        'pcm' => 1,
        'pt' => 1,
        'si' => 1,
        'ti' => 1,
        'wa' => 1,
        'zu' => 1,
        'ar' => 2,
        'ars' => 2,
        'be' => 3,
        'ru' => 3,
        'uk' => 3,
        'blo' => 4,
        'cv' => 4,
        'ksh' => 4,
        'lag' => 4,
        'bm' => 5,
        'bo' => 5,
        'dz' => 5,
        'hnj' => 5,
        'id' => 5,
        'ig' => 5,
        'ii' => 5,
        'ja' => 5,
        'jbo' => 5,
        'jv' => 5,
        'jw' => 5,
        'kde' => 5,
        'kea' => 5,
        'km' => 5,
        'ko' => 5,
        'lkt' => 5,
        'lo' => 5,
        'ms' => 5,
        'my' => 5,
        'nqo' => 5,
        'osa' => 5,
        'sah' => 5,
        'ses' => 5,
        'sg' => 5,
        'su' => 5,
        'th' => 5,
        'to' => 5,
        'tpi' => 5,
        'und' => 5,
        'vi' => 5,
        'wo' => 5,
        'yo' => 5,
        'yue' => 5,
        'zh' => 5,
        'br' => 6,
        'bs' => 7,
        'hr' => 7,
        'sh' => 7,
        'sr' => 7,
        'ceb' => 8,
        'fil' => 8,
        'tl' => 8,
        'cs' => 9,
        'sk' => 9,
        'cy' => 10,
        'dsb' => 11,
        'hsb' => 11,
        'sl' => 11,
        'ga' => 12,
        'gd' => 13,
        'gv' => 14,
        'he' => 15,
        'iu' => 15,
        'naq' => 15,
        'sat' => 15,
        'se' => 15,
        'sma' => 15,
        'smi' => 15,
        'smj' => 15,
        'smn' => 15,
        'sms' => 15,
        'is' => 16,
        'mk' => 16,
        'kw' => 17,
        'lt' => 18,
        'lv' => 19,
        'prg' => 19,
        'mo' => 20,
        'ro' => 20,
        'mt' => 21,
        'pl' => 22,
        'sgs' => 23,
        'shi' => 24,
        'tzm' => 25,
    ];

    // Conditions contain alternatives of ANDed [modulus, negated, ranges] relations.
    private const array GROUPS = [
        [
            self::CATEGORIES => ['one', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [0, false, [[1, 1]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [0, false, [[0, 1]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['zero', 'one', 'two', 'few', 'many', 'other'],
            self::CONDITIONS => [
              ['zero', [
                [
                  [0, false, [[0, 0]]],
                ],
              ]],
              ['one', [
                [
                  [0, false, [[1, 1]]],
                ],
              ]],
              ['two', [
                [
                  [0, false, [[2, 2]]],
                ],
              ]],
              ['few', [
                [
                  [100, false, [[3, 10]]],
                ],
              ]],
              ['many', [
                [
                  [100, false, [[11, 99]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'few', 'many'],
            self::CONDITIONS => [
              ['one', [
                [
                  [10, false, [[1, 1]]],
                  [100, true, [[11, 11]]],
                ],
              ]],
              ['few', [
                [
                  [10, false, [[2, 4]]],
                  [100, true, [[12, 14]]],
                ],
              ]],
            ],
            self::FALLBACK => 'many',
        ],
        [
            self::CATEGORIES => ['zero', 'one', 'other'],
            self::CONDITIONS => [
              ['zero', [
                [
                  [0, false, [[0, 0]]],
                ],
              ]],
              ['one', [
                [
                  [0, false, [[1, 1]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['other'],
            self::CONDITIONS => [],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'two', 'few', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [10, false, [[1, 1]]],
                  [100, true, [[11, 11], [71, 71], [91, 91]]],
                ],
              ]],
              ['two', [
                [
                  [10, false, [[2, 2]]],
                  [100, true, [[12, 12], [72, 72], [92, 92]]],
                ],
              ]],
              ['few', [
                [
                  [10, false, [[3, 4], [9, 9]]],
                  [100, true, [[10, 19], [70, 79], [90, 99]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'few', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [10, false, [[1, 1]]],
                  [100, true, [[11, 11]]],
                ],
              ]],
              ['few', [
                [
                  [10, false, [[2, 4]]],
                  [100, true, [[12, 14]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [0, false, [[1, 1], [2, 2], [3, 3]]],
                ],
                [
                  [10, true, [[4, 4], [6, 6], [9, 9]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'few', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [0, false, [[1, 1]]],
                ],
              ]],
              ['few', [
                [
                  [0, false, [[2, 4]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['zero', 'one', 'two', 'few', 'many', 'other'],
            self::CONDITIONS => [
              ['zero', [
                [
                  [0, false, [[0, 0]]],
                ],
              ]],
              ['one', [
                [
                  [0, false, [[1, 1]]],
                ],
              ]],
              ['two', [
                [
                  [0, false, [[2, 2]]],
                ],
              ]],
              ['few', [
                [
                  [0, false, [[3, 3]]],
                ],
              ]],
              ['many', [
                [
                  [0, false, [[6, 6]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'two', 'few', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [100, false, [[1, 1]]],
                ],
              ]],
              ['two', [
                [
                  [100, false, [[2, 2]]],
                ],
              ]],
              ['few', [
                [
                  [100, false, [[3, 4]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'two', 'few', 'many', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [0, false, [[1, 1]]],
                ],
              ]],
              ['two', [
                [
                  [0, false, [[2, 2]]],
                ],
              ]],
              ['few', [
                [
                  [0, false, [[3, 6]]],
                ],
              ]],
              ['many', [
                [
                  [0, false, [[7, 10]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'two', 'few', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [0, false, [[1, 1], [11, 11]]],
                ],
              ]],
              ['two', [
                [
                  [0, false, [[2, 2], [12, 12]]],
                ],
              ]],
              ['few', [
                [
                  [0, false, [[3, 10], [13, 19]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'two', 'few', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [10, false, [[1, 1]]],
                ],
              ]],
              ['two', [
                [
                  [10, false, [[2, 2]]],
                ],
              ]],
              ['few', [
                [
                  [100, false, [[0, 0], [20, 20], [40, 40], [60, 60], [80, 80]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'two', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [0, false, [[1, 1]]],
                ],
              ]],
              ['two', [
                [
                  [0, false, [[2, 2]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [10, false, [[1, 1]]],
                  [100, true, [[11, 11]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['zero', 'one', 'two', 'few', 'many', 'other'],
            self::CONDITIONS => [
              ['zero', [
                [
                  [0, false, [[0, 0]]],
                ],
              ]],
              ['one', [
                [
                  [0, false, [[1, 1]]],
                ],
              ]],
              ['two', [
                [
                  [100, false, [[2, 2], [22, 22], [42, 42], [62, 62], [82, 82]]],
                ],
                [
                  [1000, false, [[0, 0]]],
                  [100000, false, [[1000, 20000], [40000, 40000], [60000, 60000], [80000, 80000]]],
                ],
                [
                  [0, true, [[0, 0]]],
                  [1000000, false, [[100000, 100000]]],
                ],
              ]],
              ['few', [
                [
                  [100, false, [[3, 3], [23, 23], [43, 43], [63, 63], [83, 83]]],
                ],
              ]],
              ['many', [
                [
                  [0, true, [[1, 1]]],
                  [100, false, [[1, 1], [21, 21], [41, 41], [61, 61], [81, 81]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'few', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [10, false, [[1, 1]]],
                  [100, true, [[11, 19]]],
                ],
              ]],
              ['few', [
                [
                  [10, false, [[2, 9]]],
                  [100, true, [[11, 19]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['zero', 'one', 'other'],
            self::CONDITIONS => [
              ['zero', [
                [
                  [10, false, [[0, 0]]],
                ],
                [
                  [100, false, [[11, 19]]],
                ],
              ]],
              ['one', [
                [
                  [10, false, [[1, 1]]],
                  [100, true, [[11, 11]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'few', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [0, false, [[1, 1]]],
                ],
              ]],
              ['few', [
                [
                  [0, false, [[0, 0]]],
                ],
                [
                  [0, true, [[1, 1]]],
                  [100, false, [[1, 19]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'two', 'few', 'many', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [0, false, [[1, 1]]],
                ],
              ]],
              ['two', [
                [
                  [0, false, [[2, 2]]],
                ],
              ]],
              ['few', [
                [
                  [0, false, [[0, 0]]],
                ],
                [
                  [100, false, [[3, 10]]],
                ],
              ]],
              ['many', [
                [
                  [100, false, [[11, 19]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'few', 'many'],
            self::CONDITIONS => [
              ['one', [
                [
                  [0, false, [[1, 1]]],
                ],
              ]],
              ['few', [
                [
                  [10, false, [[2, 4]]],
                  [100, true, [[12, 14]]],
                ],
              ]],
            ],
            self::FALLBACK => 'many',
        ],
        [
            self::CATEGORIES => ['one', 'two', 'few', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [10, false, [[1, 1]]],
                  [100, true, [[11, 11]]],
                ],
              ]],
              ['two', [
                [
                  [0, false, [[2, 2]]],
                ],
              ]],
              ['few', [
                [
                  [0, true, [[2, 2]]],
                  [10, false, [[2, 9]]],
                  [100, true, [[11, 19]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'few', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [0, false, [[0, 0]]],
                ],
                [
                  [0, false, [[1, 1]]],
                ],
              ]],
              ['few', [
                [
                  [0, false, [[2, 10]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
        [
            self::CATEGORIES => ['one', 'other'],
            self::CONDITIONS => [
              ['one', [
                [
                  [0, false, [[0, 1]]],
                ],
                [
                  [0, false, [[11, 99]]],
                ],
              ]],
            ],
            self::FALLBACK => 'other',
        ],
    ];

    /**
     * @param string $tag Canonical language tag
     * @return int|null Group for an exact match
     */
    public static function groupForTag(string $tag): ?int
    {
        return self::GROUP_BY_TAG[$tag] ?? null;
    }

    /**
     * @param int $group Group returned by groupForTag()
     * @return list<string> Reachable integer categories in CLDR order
     */
    public static function categories(int $group): array
    {
        return self::GROUPS[$group][self::CATEGORIES];
    }

    /**
     * @param int $group Group returned by groupForTag()
     * @param int $count Signed integer count
     * @return string Category for the magnitude of the count
     */
    public static function select(int $group, int $count): string
    {
        $rule = self::GROUPS[$group];
        foreach ($rule[self::CONDITIONS] as [$category, $alternatives]) {
            foreach ($alternatives as $relations) {
                foreach ($relations as [$modulus, $negated, $ranges]) {
                    $value = $modulus === 0 ? abs($count) : abs($count % $modulus);
                    $inside = false;
                    foreach ($ranges as [$start, $end]) {
                        if ($start <= $value && $value <= $end) {
                            $inside = true;
                            break;
                        }
                    }
                    if ($inside === $negated) {
                        continue 2;
                    }
                }
                return $category;
            }
        }
        return $rule[self::FALLBACK];
    }
}
