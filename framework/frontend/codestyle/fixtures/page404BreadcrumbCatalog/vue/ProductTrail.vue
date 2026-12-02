<script setup lang="ts">
import { HilosBreadcrumb as ShopTrail } from '@hilos/vue/base'
</script>

<template>
  <shop-trail :crumbs="[{ page: 'parent', label: 'Shop' }]" />
</template>
