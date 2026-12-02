<script setup lang="ts">
import { HilosView } from '@hilos/vue/base'
import { HilosPages } from '@hilos/core/base'
import { PAGE_PRODUCT } from './keys.js'
import Goods from './Goods.vue'
import Section from './Section.vue'

const pages = {
  [PAGE_PRODUCT]: Goods,
  [HilosPages.HOME]: Goods,
  section: Section,
}
</script>

<template>
  <HilosView :pages="pages" />
</template>
