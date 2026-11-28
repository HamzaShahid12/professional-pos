<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import BrandMark from '../Components/Common/BrandMark.vue';

const brand = computed(() => usePage().props.brand);
</script>

<template>
    <div class="auth-wrap">
        <div class="auth-card">
            <div class="auth-brand">
                <BrandMark :size="48" />
                <div><strong>{{ brand?.name || 'Professional POS' }}</strong><div class="muted" style="font-size: 12px">Retail, inventory and accounting</div></div>
            </div>
            <slot />
        </div>
        <p class="auth-foot">&copy; {{ new Date().getFullYear() }} {{ brand?.name || 'Professional POS' }}</p>
    </div>
</template>