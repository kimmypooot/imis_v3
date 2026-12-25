<script setup>
import InputLabel from '@cscro8/ui/Components/Forms/InputLabel.vue';
import InputError from '@cscro8/ui/Components/Forms/InputError.vue';
import Textarea from '@cscro8/ui/Components/Forms/Textarea.vue';
import TextInput from '@cscro8/ui/Components/Forms/TextInput.vue';
import Checkbox from '@cscro8/ui/Components/Forms/Checkbox.vue';

// The written order of a cancellation or recall for service exigency (CSC OM No. 59, s. 2026, V.B.2).
defineProps({ form: { type: Object, required: true } });
</script>

<template>
    <div class="space-y-3">
        <Checkbox id="recall-exigency" v-model="form.service_exigency" label="Ordered for service exigency (the days are not forfeited)" />
        <template v-if="form.service_exigency">
            <div>
                <InputLabel for="recall-work" required>Required work</InputLabel>
                <Textarea id="recall-work" v-model="form.required_work" class="mt-1" required />
                <InputError :message="form.errors.required_work" />
            </div>
            <div>
                <InputLabel for="recall-defer" required>Why it can't be deferred or otherwise covered</InputLabel>
                <Textarea id="recall-defer" v-model="form.why_not_deferred" class="mt-1" required />
                <InputError :message="form.errors.why_not_deferred" />
            </div>
            <TextInput id="recall-authority" v-model="form.issuing_authority" label="Issuing authority" required :error="form.errors.issuing_authority" />
        </template>
    </div>
</template>
