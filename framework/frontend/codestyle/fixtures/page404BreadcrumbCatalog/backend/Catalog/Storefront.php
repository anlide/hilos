<?php

namespace Shop\Catalog;

use Shop\Constants\PageConstants as Keys;

final class Storefront
{
    public static function pages(): array
    {
        return [
            Keys::DETAILS => ['label' => 'Details'],
            'parent' => ['breadcrumb' => 'details'],
        ];
    }
}
