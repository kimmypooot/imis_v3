<script setup>
import { computed, ref, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import Modal from '@cscro8/ui/Components/Feedback/Modal.vue';
import Alert from '@cscro8/ui/Components/Feedback/Alert.vue';
import Button from '@cscro8/ui/Components/UI/Button.vue';
import Tabs from '@cscro8/ui/Components/UI/Tabs.vue';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';
import StatusBadge from '@cscro8/ui/Components/UI/StatusBadge.vue';
import ActionButton from '@cscro8/ui/Components/UI/ActionButton.vue';
import DataTable from '@cscro8/ui/Components/UI/DataTable.vue';
import TextInput from '@cscro8/ui/Components/Forms/TextInput.vue';
import Textarea from '@cscro8/ui/Components/Forms/Textarea.vue';
import FormGroup from '@cscro8/ui/Components/Forms/FormGroup.vue';
import Select from '@cscro8/ui/Components/Forms/Select.vue';
import Checkbox from '@cscro8/ui/Components/Forms/Checkbox.vue';
import CheckboxGroup from '@cscro8/ui/Components/Forms/CheckboxGroup.vue';
import { useAuthorization } from '../../Composables/useAuthorization';
import { confirm } from '@cscro8/ui/Composables/useDialog.js';
import { formatDateTime } from '../../Utils/datetime';

/**
 * The legacy "Manage Projects" modal (extra-large) for adding or editing
 * a system, with its roles editor. Tabs: Details · Dashboard listing ·
 * Roles · Maintenance (the last two once the system exists). Details and
 * listing save together; roles and maintenance save as you go, each
 * through its own permission-checked endpoint.
 */
const props = defineProps({
    open: { type: Boolean, required: true },
    system: { type: Object, default: null },
    options: { type: Object, required: true /** statusOptions, visibilityOptions, organizationalUnitOptions, committeeOptions */ },
});

const emit = defineEmits(['close']);

const { can } = useAuthorization();

const roleColumns = computed(() => [
    { key: 'name', label: 'Role name' },
    { key: 'launch_url', label: 'Launch URL', value: (role) => role.launch_url || 'System URL' },
    { key: 'users_count', label: 'People', align: 'center' },
    { key: 'status', label: 'Status', align: 'center' },
    ...(can('applications.update') ? [{ key: 'actions', label: '', sortable: false, export: false, align: 'right' }] : []),
]);
const isNew = computed(() => props.system === null);
const canManageDatabase = computed(() => can('hub_links.sync'));

const tab = ref('details');
const tabs = computed(() => [
    { key: 'details', label: 'Details', icon: 'grid' },
    { key: 'listing', label: 'Dashboard listing', icon: 'building' },
    ...(isNew.value ? [] : [{ key: 'roles', label: 'Roles', icon: 'key', badge: props.system.roles.length || null }]),
    ...(isNew.value || !can('applications.update') ? [] : [{ key: 'hub', label: 'Hub connection', icon: 'globe' }]),
    ...(isNew.value || !can('applications.maintenance') ? [] : [{ key: 'maintenance', label: 'Maintenance', icon: 'exclamation' }]),
]);

const fields = (system) => ({
    name: system?.name ?? '',
    short_name: system?.short_name ?? '',
    description: system?.description ?? '',
    icon: system?.icon ?? '',
    url: system?.url ?? '',
    category: system?.category ?? '',
    organizational_unit_id: system?.organizational_unit_id ?? '',
    status: system?.status ?? 'active',
    visibility: system?.visibility ?? 'authenticated',
    sort_order: system?.sort_order ?? 0,
    new_until: system?.new_until ?? '',
    retires_on: system?.retires_on ?? '',
    external: system?.external ?? true,
    featured: system?.featured ?? false,
    requires_access: system?.requires_access ?? false,
    listed_unit_ids: [...(system?.listed_unit_ids ?? [])],
    listed_committee_ids: [...(system?.listed_committee_ids ?? [])],
    // Hub Links Sync; sent only by people who may set it. The password is never sent back, only whether one is set.
    ...(canManageDatabase.value
        ? { database_name: system?.database_name ?? '', database_username: system?.database_username ?? '', database_password: '', database_password_clear: false }
        : {}),
});

const form = useForm(fields(props.system));
const maintenanceForm = useForm({ under_maintenance: true, maintenance_message: '' });
const roleForm = useForm({ name: '', code: '', description: '', launch_url: '', sort_order: 0 });
const editingRoleId = ref(null);
const hubForm = useForm({ feed: false });
const copied = ref(false);

watch(
    () => [props.open, props.system?.id],
    ([open]) => {
        if (!open) return;
        form.defaults(fields(props.system));
        form.reset();
        form.clearErrors();
        maintenanceForm.maintenance_message = props.system?.maintenance_message ?? '';
        cancelRoleEdit();
        hubForm.reset();
        hubForm.clearErrors();
        copied.value = false;
        tab.value = 'details';
    },
    { immediate: true },
);

const close = () => emit('close');

const save = () => {
    // "Saved" keeps the button lit for a moment; pressing it again has nothing to send.
    if (!isNew.value && !form.isDirty) return;

    const onSaved = () => {
        if (isNew.value) return close();
        // A saved password is not kept in the form; the field shows "Set" instead.
        if (canManageDatabase.value) Object.assign(form, { database_password: '', database_password_clear: false });
        form.defaults();
    };
    const options = { preserveScroll: true, onSuccess: onSaved };
    form.transform((data) => ({ ...data, organizational_unit_id: data.organizational_unit_id || null }));

    if (isNew.value) form.post('/admin/applications', options);
    else form.put(`/admin/applications/${props.system.id}`, options);
};

// ── Roles (legacy role rows) ─────────────────────────────────────────

function cancelRoleEdit() {
    editingRoleId.value = null;
    roleForm.reset();
    roleForm.clearErrors();
}

const editRole = (role) => {
    editingRoleId.value = role.id;
    roleForm.clearErrors();
    Object.assign(roleForm, { name: role.name, code: role.code ?? '', description: role.description ?? '', launch_url: role.launch_url ?? '', sort_order: role.sort_order });
};

const saveRole = () => {
    const base = `/admin/applications/${props.system.id}/roles`;
    const options = { preserveScroll: true, onSuccess: cancelRoleEdit };

    if (editingRoleId.value) roleForm.put(`${base}/${editingRoleId.value}`, options);
    else roleForm.post(base, options);
};

const toggleRole = async (role) => {
    const deactivating = role.status === 'active';
    if (deactivating && role.users_count > 0) {
        await confirm({
            title: 'Role still in use',
            text: `${role.users_count} ${role.users_count === 1 ? 'person holds' : 'people hold'} "${role.name}". Move them to another role under System Access first.`,
            icon: 'warning',
            confirmText: 'OK',
        });

        return;
    }

    const confirmed = await confirm({
        title: deactivating ? `Deactivate "${role.name}"?` : `Activate "${role.name}"?`,
        text: deactivating ? 'It will no longer be offered when assigning access.' : 'It can be assigned again.',
        tone: deactivating ? 'danger' : 'primary',
        confirmText: deactivating ? 'Deactivate' : 'Activate',
    });

    if (confirmed) {
        router.patch(`/admin/applications/${props.system.id}/roles/${role.id}/status`, { status: deactivating ? 'inactive' : 'active' }, { preserveScroll: true });
    }
};

// For good, unlike deactivating; only a Super Administrator is offered it.
const isSuperAdmin = computed(() => usePage().props.auth.roles.includes('super-admin'));

const deleteRole = async (role) => {
    if (role.users_count > 0) {
        await confirm({
            title: 'Role still in use',
            text: `${role.users_count} ${role.users_count === 1 ? 'person holds' : 'people hold'} "${role.name}". Move them to another role under System Access first.`,
            icon: 'warning',
            confirmText: 'OK',
        });

        return;
    }

    const confirmed = await confirm({
        title: `Delete "${role.name}"?`,
        text: 'This cannot be undone. To keep it for later, deactivate it instead.',
        tone: 'danger',
        confirmText: 'Delete',
    });

    if (confirmed) {
        router.delete(`/admin/applications/${props.system.id}/roles/${role.id}`, { preserveScroll: true, onSuccess: cancelRoleEdit });
    }
};

// ── Hub connection ───────────────────────────────────────────────────
const hub = computed(() => props.system?.hub ?? null);
const hubEnvironment = computed(() => (hub.value?.environment ?? []).map((line) => `# ${line.note}\n${line.key}=${line.value}`).join('\n'));
const hubAudience = computed(() => hub.value?.environment.find((line) => line.key === 'IMIS_SSO_AUDIENCE')?.value ?? '');
const newFeedKey = computed(() => hub.value?.environment.some((line) => line.key === 'IMIS_FEED_KEY' && line.value) ?? false);

const connectHub = () => {
    hubForm.transform((data) => ({ feed: data.feed && props.options.canStartFeed && !hub.value?.has_feed }));
    hubForm.post(`/admin/applications/${props.system.id}/hub`, { preserveScroll: true, onSuccess: () => hubForm.reset() });
};

const disconnectHub = async () => {
    const confirmed = await confirm({
        title: `Disconnect ${props.system.name}?`,
        text: 'Launching it from IMIS will no longer sign people in. Its roles, access and summary feed are kept.',
        tone: 'danger',
        confirmText: 'Disconnect',
    });

    if (confirmed) router.delete(`/admin/applications/${props.system.id}/hub`, { preserveScroll: true });
};

const copyEnvironment = async () => {
    await navigator.clipboard.writeText(hubEnvironment.value);
    copied.value = true;
};

// ── Maintenance ──────────────────────────────────────────────────────
const saveMaintenance = (underMaintenance) => {
    maintenanceForm.under_maintenance = underMaintenance;
    maintenanceForm.patch(`/admin/applications/${props.system.id}/maintenance`, { preserveScroll: true });
};

const endMaintenance = async () => {
    const confirmed = await confirm({
        title: 'End maintenance?',
        text: `${props.system.name} will be launchable again and its notice removed.`,
        confirmText: 'End maintenance',
    });

    if (confirmed) saveMaintenance(false);
};

const canSaveDetails = computed(() => (isNew.value ? can('applications.create') : can('applications.update')));
</script>

<template>
    <Modal
        :open="open"
        :title="isNew ? 'Add New System' : `Edit System — ${system.name}`"
        :tone="isNew ? 'success' : 'primary'"
        :icon="isNew ? 'plus' : 'pencil'"
        size="xl"
        @close="close"
    >
        <template v-if="!isNew" #summary>
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <span class="font-semibold text-text">{{ system.name }}</span>
                <span v-if="system.short_name" class="text-text-muted">{{ system.short_name }}</span>
                <StatusBadge :status="system.status" />
                <StatusBadge v-if="system.under_maintenance" status="maintenance" label="Under Maintenance" />
                <span class="text-xs text-text-muted">{{ system.users_count }} {{ system.users_count === 1 ? 'person has' : 'people have' }} access</span>
            </div>
        </template>

        <Tabs v-model="tab" :tabs="tabs">
            <!-- Details -->
            <template #details>
                <form id="system-form" @submit.prevent="save">
                    <fieldset :disabled="!canSaveDetails" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <div class="sm:col-span-2">
                            <TextInput id="system-name" v-model="form.name" label="System name" required :error="form.errors.name" />
                        </div>
                        <div>
                            <TextInput id="system-short" v-model="form.short_name" label="Code / short name" :error="form.errors.short_name" />
                        </div>
                        <div class="sm:col-span-2 lg:col-span-3">
                            <FormGroup id="system-description" label="Description" :error="form.errors.description">
                                <Textarea id="system-description" v-model="form.description" :invalid="!!form.errors.description" />
                            </FormGroup>
                        </div>
                        <div class="sm:col-span-2">
                            <TextInput id="system-url" v-model="form.url" type="url" label="Launch URL" :error="form.errors.url" />
                        </div>
                        <div>
                            <TextInput id="system-icon" v-model="form.icon" label="Icon name" :error="form.errors.icon" />
                        </div>
                        <FormGroup id="system-office" label="Managing office" :error="form.errors.organizational_unit_id">
                            <Select
                                id="system-office"
                                v-model="form.organizational_unit_id"
                                :options="[{ value: '', label: '— None —' }, ...options.organizationalUnitOptions.map((unit) => ({ value: unit.id, label: unit.name }))]"
                            />
                        </FormGroup>
                        <div>
                            <TextInput id="system-category" v-model="form.category" label="Category" :error="form.errors.category" />
                        </div>
                        <div>
                            <TextInput id="system-sort" v-model="form.sort_order" type="number" label="Display order" required :error="form.errors.sort_order" />
                        </div>
                        <FormGroup id="system-status" label="Status" required :error="form.errors.status">
                            <Select id="system-status" v-model="form.status" :options="options.statusOptions" />
                        </FormGroup>
                        <FormGroup id="system-visibility" label="Visible to" required :error="form.errors.visibility">
                            <Select id="system-visibility" v-model="form.visibility" :options="options.visibilityOptions" />
                        </FormGroup>
                        <div>
                            <TextInput id="system-new-until" v-model="form.new_until" type="date" label="New until" helper-text="Shows a “New” badge through this date." :error="form.errors.new_until" />
                        </div>
                        <div>
                            <TextInput id="system-retires-on" v-model="form.retires_on" type="date" label="Retires on" helper-text="Shows “Retiring” through this date, then “Archive”. Does not block access." :error="form.errors.retires_on" />
                        </div>
                        <div class="space-y-2 sm:col-span-2 lg:col-span-3">
                            <Checkbox id="system-requires-access" v-model="form.requires_access" label="Restricted — only people with a role in this system can launch it" />
                            <Checkbox id="system-external" v-model="form.external" label="External system (opens outside IMIS)" />
                            <Checkbox id="system-featured" v-model="form.featured" label="Featured" />
                        </div>
                    </fieldset>
                    <!-- Hub Links Sync: where this system keeps its data, on IMIS's own database server. -->
                    <fieldset v-if="canManageDatabase" :disabled="!canSaveDetails" class="mt-6 grid gap-4 border-t border-border pt-4 sm:grid-cols-2 lg:grid-cols-3">
                        <legend class="sr-only">Database</legend>
                        <div class="sm:col-span-2 lg:col-span-3">
                            <h3 class="text-sm font-semibold text-text">Database</h3>
                            <p class="text-sm text-text-muted">Used by Hub Links Sync to keep this system's links to IMIS accounts in step. Add a username and password only if this system's database has its own login (copy them from its .env).</p>
                        </div>
                        <TextInput id="system-database" v-model="form.database_name" label="Database name" autocomplete="off" :error="form.errors.database_name" />
                        <TextInput id="system-database-user" v-model="form.database_username" label="Username" helper-text="Blank: IMIS's own login" autocomplete="off" :error="form.errors.database_username" />
                        <div class="space-y-2">
                            <TextInput
                                id="system-database-password"
                                v-model="form.database_password"
                                type="password"
                                label="Password"
                                autocomplete="new-password"
                                :helper-text="system?.has_database_password ? 'Set. Leave blank to keep it.' : 'Not set.'"
                                :disabled="form.database_password_clear"
                                :error="form.errors.database_password"
                            />
                            <Checkbox v-if="system?.has_database_password" id="system-database-password-clear" v-model="form.database_password_clear" label="Remove the saved password" />
                        </div>
                    </fieldset>
                </form>
            </template>

            <!-- Dashboard listing -->
            <template #listing>
                <fieldset :disabled="!canSaveDetails" class="space-y-5">
                    <p class="text-sm text-text-muted">
                        On the dashboard's Systems Directory this system appears under its managing office. List it
                        under other offices or committees too (the legacy dashboard placements).
                    </p>
                    <CheckboxGroup
                        id="system-listed-units"
                        v-model="form.listed_unit_ids"
                        legend="Also list under these offices"
                        :options="options.organizationalUnitOptions.map((unit) => ({ value: unit.id, label: unit.name }))"
                        :error="form.errors.listed_unit_ids"
                    />
                    <CheckboxGroup
                        id="system-listed-committees"
                        v-model="form.listed_committee_ids"
                        legend="List under these committees"
                        empty-text="No active committees yet."
                        :options="options.committeeOptions.map((committee) => ({ value: committee.id, label: committee.name }))"
                        :error="form.errors.listed_committee_ids"
                    />
                </fieldset>
            </template>

            <!-- Roles -->
            <template v-if="!isNew" #roles>
                <div class="space-y-4">
                    <p class="text-sm text-text-muted">
                        The roles that exist inside {{ system.name }}. Give people a role under <strong>System Access</strong>
                        or <strong>User Access</strong>. A role can have its own launch URL (e.g. an admin page).
                    </p>

                    <DataTable :columns="roleColumns" :page-size-select="false" :rows="system.roles" :caption="`Roles in ${system.name}`" :export-name="`imis-system-roles-${system.id}`" :numbered="false" :searchable="false" :exportable="false" density="compact" :row-class="(role) => (editingRoleId === role.id ? 'bg-info-bg/40' : undefined)" empty-text="No roles yet — add the first one below.">
                        <template #cell-name="{ row }">
                            <div class="font-medium text-text">{{ row.name }}</div>
                            <div v-if="row.description" class="text-xs text-text-muted">{{ row.description }}</div>
                        </template>
                        <template #cell-launch_url="{ row }"><span class="block max-w-56 truncate text-text-muted">{{ row.launch_url || 'System URL' }}</span></template>
                        <template #cell-status="{ row }"><StatusBadge :status="row.status" /></template>
                        <template #cell-actions="{ row }">
                            <div class="flex justify-end gap-1">
                                <ActionButton icon="pencil" :label="`Edit role ${row.name}`" @click="editRole(row)" />
                                <ActionButton
                                    icon="power"
                                    :tone="row.status === 'active' ? 'danger' : 'success'"
                                    :label="`${row.status === 'active' ? 'Deactivate' : 'Activate'} role ${row.name}`"
                                    @click="toggleRole(row)"
                                />
                                <ActionButton v-if="isSuperAdmin" icon="trash" tone="danger" :label="`Delete role ${row.name}`" @click="deleteRole(row)" />
                            </div>
                        </template>
                    </DataTable>

                    <form v-if="can('applications.update')" class="rounded-md border border-dashed border-border p-4" @submit.prevent="saveRole">
                        <p class="mb-3 flex items-center gap-2 text-sm font-semibold text-text">
                            <Icon :name="editingRoleId ? 'pencil' : 'plus'" size="sm" />
                            {{ editingRoleId ? 'Edit role' : 'Add a role' }}
                        </p>
                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <div>
                                <TextInput id="role-name" v-model="roleForm.name" label="Role name" required :error="roleForm.errors.name" />
                            </div>
                            <div>
                                <TextInput id="role-code" v-model="roleForm.code" label="Code (optional)" placeholder="e.g. esd_admin" :error="roleForm.errors.code" />
                            </div>
                            <div>
                                <TextInput id="role-description" v-model="roleForm.description" label="Description" :error="roleForm.errors.description" />
                            </div>
                            <div>
                                <TextInput id="role-url" v-model="roleForm.launch_url" type="url" label="Launch URL (optional)" :error="roleForm.errors.launch_url" />
                            </div>
                            <div>
                                <TextInput id="role-order" v-model="roleForm.sort_order" type="number" label="Order" required :error="roleForm.errors.sort_order" />
                            </div>
                        </div>
                        <div class="mt-3 flex gap-2">
                            <Button type="submit" variant="success" :loading="roleForm.processing">{{ editingRoleId ? 'Save role' : 'Add role' }}</Button>
                            <Button v-if="editingRoleId" variant="secondary" @click="cancelRoleEdit" icon="close">Cancel</Button>
                        </div>
                    </form>
                </div>
            </template>

            <!-- Hub connection -->
            <template v-if="!isNew" #hub>
                <div class="space-y-4">
                    <p class="text-sm text-text-muted">
                        A Laravel system under IMIS signs people in with a one-time token IMIS adds when they launch it.
                        Connect it here, then copy the settings below into the system's <code>.env</code>.
                    </p>

                    <Alert v-if="hub.connected_at" tone="success">
                        Connected since {{ formatDateTime(hub.connected_at) }}. Launches to <strong>{{ hubAudience }}</strong> sign people in.
                    </Alert>
                    <Alert v-else-if="hub.in_config" tone="info">
                        Its host is listed in <code>SSO_HUB_HOSTS</code>, so launches already sign people in. Connect it to manage it from here.
                    </Alert>
                    <Alert v-if="hubForm.errors.url" tone="danger">{{ hubForm.errors.url }}</Alert>

                    <div v-if="!hub.connected_at || (options.canStartFeed && !hub.has_feed)" class="space-y-3 rounded-md border border-dashed border-border p-4">
                        <p class="text-sm text-text">
                            <template v-if="!hub.connected_at">Connecting also clears role launch URLs that point to other hosts (left over from a legacy subsystem).</template>
                            <template v-else>Start the summary feed IMIS collects for the Executive Dashboard.</template>
                        </p>
                        <Checkbox
                            v-if="options.canStartFeed && !hub.has_feed"
                            id="hub-feed"
                            v-model="hubForm.feed"
                            label="Start its Executive Dashboard summary feed (makes a feed key, shown once)"
                        />
                        <p v-if="hubForm.errors.feed" class="text-sm text-danger-fg">{{ hubForm.errors.feed }}</p>
                        <Button
                            variant="success"
                            :loading="hubForm.processing"
                            :disabled="hub.connected_at && !hubForm.feed"
                            @click="connectHub"
                        >
                            {{ hub.connected_at ? 'Start summary feed' : 'Connect to the hub' }}
                        </Button>
                    </div>

                    <div v-if="hub.connected_at || hub.in_config" class="space-y-2">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="text-sm font-semibold text-text">Settings for the system's .env</h3>
                            <Button variant="secondary" size="sm" icon="copy" @click="copyEnvironment">{{ copied ? 'Copied' : 'Copy' }}</Button>
                        </div>
                        <Alert v-if="newFeedKey" tone="warning">The feed key is shown only now. Copy it before closing this window.</Alert>
                        <pre class="overflow-x-auto rounded-md bg-surface-muted p-3 font-mono text-xs text-text">{{ hubEnvironment }}</pre>
                        <p class="text-xs text-text-muted">
                            The system also needs its <code>/sso</code> sign-in page and <code>/sso/logout</code>; see
                            <code>docs/architecture.md</code> (Laravel systems under IMIS).
                        </p>
                    </div>

                    <div v-if="hub.connected_at" class="border-t border-border pt-4">
                        <Button variant="danger" icon="power" @click="disconnectHub">Disconnect</Button>
                    </div>
                </div>
            </template>

            <!-- Maintenance -->
            <template v-if="!isNew" #maintenance>
                <div class="space-y-4">
                    <Alert v-if="system.under_maintenance" tone="warning">
                        Under maintenance since {{ formatDateTime(system.maintenance_started_at) }}. Only people who manage
                        maintenance can launch it.
                    </Alert>
                    <p v-else class="text-sm text-text-muted">
                        While under maintenance, the portal shows a notice and withholds the launch link from everyone
                        except people who manage maintenance.
                    </p>
                    <FormGroup id="maintenance-message" label="Notice shown to users" helper-text="Optional — e.g. when it will be back." :error="maintenanceForm.errors.maintenance_message">
                        <Textarea id="maintenance-message" v-model="maintenanceForm.maintenance_message" :invalid="!!maintenanceForm.errors.maintenance_message" />
                    </FormGroup>
                    <div class="flex flex-wrap gap-2">
                        <Button :variant="system.under_maintenance ? 'secondary' : 'danger'" :loading="maintenanceForm.processing" @click="saveMaintenance(true)">
                            {{ system.under_maintenance ? 'Update notice' : 'Start maintenance' }}
                        </Button>
                        <Button v-if="system.under_maintenance" variant="success" @click="endMaintenance">End maintenance</Button>
                    </div>
                </div>
            </template>
        </Tabs>

        <template #footer>
            <Button variant="secondary" @click="close" icon="close">Close</Button>
            <Button
                v-if="(tab === 'details' || tab === 'listing') && canSaveDetails"
                type="submit"
                form="system-form"
                :variant="isNew ? 'success' : 'primary'"
                :loading="form.processing"
                :disabled="!isNew && !form.isDirty"
            >
                {{ isNew ? 'Add System' : 'Save changes' }}
            </Button>
            <!-- The button shows "Saved"; this tells screen readers. -->
            <p role="status" aria-live="polite" class="sr-only">
                <template v-if="!isNew && form.recentlySuccessful">Saved.</template>
            </p>
        </template>
    </Modal>
</template>
