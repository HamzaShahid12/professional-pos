<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import AppIcon from './AppIcon.vue';

defineProps({ size: { type: Number, default: 34 } });
const brand = computed(() => usePage().props.brand);
</script>

<template>
    <span v-if="brand?.logo_url" class="brand-logo" :style="{ width: size + 'px', height: size + 'px' }"><img :src="brand.logo_url" :alt="brand.name"></span>
    <span v-else class="brand-mark" :style="{ width: size + 'px', height: size + 'px' }"><AppIcon name="building" :size="Math.round(size / 2)" /></span>
</template>