<script setup>
import { Head } from '@inertiajs/vue3';
import PortalLayout from '../../Layouts/PortalLayout.vue';
import PageHeader from '@cscro8/ui/Components/UI/PageHeader.vue';
import AgencyDirectory from '../../Components/Agencies/AgencyDirectory.vue';

defineOptions({ layout: PortalLayout });

defineProps({
    agencies: { type: Array, required: true },
    fieldOffices: { type: Array, required: true },
    sectors: { type: Array, required: true },
    statusOptions: { type: Array, required: true },
    canManage: { type: Boolean, required: true },
    ownOfficeId: { type: Number, default: null },
});
</script>

<template>
    <Head title="Agency Directory" />

    <PageHeader title="Agency Directory" :breadcrumbs="[{ label: 'Home', href: '/dashboard' }, { label: 'Agency Directory' }]" />

    <AgencyDirectory v-bind="$props" />
</template>
