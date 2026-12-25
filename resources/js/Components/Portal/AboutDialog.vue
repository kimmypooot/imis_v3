<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import Modal from '@cscro8/ui/Components/Feedback/Modal.vue';
import Badge from '@cscro8/ui/Components/UI/Badge.vue';
import Button from '@cscro8/ui/Components/UI/Button.vue';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';
import { useBranding } from '../../Composables/useBranding';
import { imisHistory } from './imisHistory';

/**
 * "About IMIS" — the legacy About pop-up, rewritten for the rebuilt
 * platform: what IMIS is, its mission, what it does today, and its story,
 * newest version first. What changed in each build is left to What's New
 * (linked here), so the release notes live in one place. The version
 * shown is the latest published release note's.
 */
defineProps({
    open: { type: Boolean, required: true },
});

defineEmits(['close']);

const page = usePage();
const brand = useBranding();
const version = computed(() => page.props.app?.version);
const year = new Date().getFullYear();

const features = [
    { icon: 'lock', title: 'One secure sign-in', text: 'A single IMIS account opens the door to every office system you are assigned to.' },
    { icon: 'key', title: 'Role-based access', text: 'Platform roles plus a role inside each system decide what you can see and launch.' },
    { icon: 'clipboard', title: 'Your HR records', text: 'Employee record, Personal Data Sheet, SALN, 201 File, Service Record and training log.' },
    { icon: 'clock', title: 'Attendance and leave', text: 'Your Daily Time Record, OB and pass slips, leave credits and CS Form No. 6.' },
    ...(page.props.flags?.paySelfService ? [{ icon: 'database', title: 'Pay', text: 'Your earnings and deductions, and payslips on request.' }] : []),
    { icon: 'calendar', title: 'Calendar of Activities', text: 'What every office has coming up, with a printable monthly sheet.' },
    { icon: 'search', title: 'Find anything fast', text: 'Search systems, offices and announcements, or press Ctrl+K to jump to any page.' },
    { icon: 'bell', title: 'Always informed', text: 'Announcements and what needs your attention are on the dashboard; notices arrive under the bell.' },
    { icon: 'shield', title: 'Accountable by design', text: 'Changes and access to HR records are logged, and you can see who opened yours.' },
    { icon: 'users', title: 'Built for everyone', text: 'Works on any device and is built with WCAG accessibility guidelines in mind.' },
];

const stack = ['Laravel', 'Vue 3', 'Inertia.js', 'Tailwind CSS', 'MySQL'];

// Newest first, so the version in use leads.
const history = [...imisHistory].reverse();
</script>

<template>
    <Modal :open="open" title="About IMIS" size="xl" @close="$emit('close')">
        <div class="space-y-8">
            <!-- Identity -->
            <div class="flex flex-col items-center gap-4 rounded-lg bg-brand px-6 py-8 text-center text-white sm:flex-row sm:text-left">
                <span class="flex h-16 w-16 shrink-0 items-center justify-center rounded-full bg-white" aria-hidden="true">
                    <img :src="brand.logo" alt="" class="h-11 w-auto" />
                </span>
                <div>
                    <p class="text-lg leading-snug font-semibold">CSC RO VIII Integrated Management Information System</p>
                    <p class="mt-1 text-sm text-white/75">Civil Service Commission Regional Office VIII · Eastern Visayas</p>
                    <span v-if="version" class="mt-3 inline-block rounded-full bg-white/15 px-3 py-0.5 text-xs font-medium">
                        Version {{ version }}
                    </span>
                </div>
            </div>

            <div class="grid gap-6 md:grid-cols-2">
                <section>
                    <h3 class="text-sm font-semibold text-text">What IMIS is</h3>
                    <p class="mt-2 text-sm leading-relaxed text-text-muted">
                        IMIS is the official digital platform of CSC Regional Office VIII. It gives every staff member one
                        secure place to reach the office's information systems and announcements, and to handle their own
                        HR matters — records, attendance, leave and pay — instead of using separate sites and logins.
                    </p>
                </section>
                <section>
                    <h3 class="text-sm font-semibold text-text">Our mission</h3>
                    <p class="mt-2 text-sm leading-relaxed text-text-muted">
                        To support CSC RO VIII in delivering responsive, data-driven public service by giving personnel
                        reliable digital tools that simplify their work, protect the integrity of the data entrusted to
                        the office, and put timely information within reach.
                    </p>
                </section>
            </div>

            <section>
                <h3 class="text-sm font-semibold text-text">What you can do</h3>
                <ul class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <li v-for="feature in features" :key="feature.title" class="flex gap-3 rounded-lg border border-border p-3">
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-info-bg text-link" aria-hidden="true">
                            <Icon :name="feature.icon" size="sm" />
                        </span>
                        <span>
                            <span class="block text-sm font-medium text-text">{{ feature.title }}</span>
                            <span class="mt-0.5 block text-xs leading-relaxed text-text-muted">{{ feature.text }}</span>
                        </span>
                    </li>
                </ul>
            </section>

            <section>
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h3 class="text-sm font-semibold text-text">Our story</h3>
                    <Link href="/whats-new" class="text-xs font-medium text-link hover:text-primary-hover" @click="$emit('close')">
                        What changed in each release
                    </Link>
                </div>
                <ol class="relative mt-4 ml-1.5 space-y-5 border-l-2 border-border pl-6">
                    <li v-for="milestone in history" :key="milestone.version" class="relative">
                        <span
                            class="absolute top-1 -left-[calc(1.5rem+0.4375rem)] h-3 w-3 rounded-full border-2 border-surface ring-2"
                            :class="milestone.current ? 'bg-accent ring-accent/30' : 'bg-primary ring-border-strong'"
                            aria-hidden="true"
                        />
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                            <span class="rounded-full bg-info-bg px-2.5 py-0.5 text-xs font-medium text-link">v{{ milestone.version }}</span>
                            <Badge v-if="milestone.current && version" tone="success" pill>Current build v{{ version }}</Badge>
                            <span class="text-sm font-medium text-text">{{ milestone.title }}</span>
                            <span v-if="milestone.when" class="text-xs text-text-muted">· {{ milestone.when }}</span>
                        </div>
                        <p class="mt-1 text-sm leading-relaxed text-text-muted">{{ milestone.text }}</p>
                        <ul v-if="milestone.current" class="mt-3 flex flex-wrap gap-2" aria-label="Technologies">
                            <li
                                v-for="item in stack"
                                :key="item"
                                class="rounded-full border border-border bg-surface px-3 py-1 text-xs font-medium text-text"
                            >
                                {{ item }}
                            </li>
                        </ul>
                    </li>
                </ol>
            </section>

            <dl class="grid gap-4 border-t border-border pt-5 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <dt class="text-xs text-text-muted">Developed by</dt>
                    <dd class="font-medium text-text">Information Technology Group (ITG)</dd>
                </div>
                <div>
                    <dt class="text-xs text-text-muted">Agency</dt>
                    <dd class="font-medium text-text">Civil Service Commission – Regional Office VIII</dd>
                </div>
                <div>
                    <dt class="text-xs text-text-muted">Location</dt>
                    <dd class="font-medium text-text">Government Center, Palo, Leyte</dd>
                </div>
                <div>
                    <dt class="text-xs text-text-muted">Release</dt>
                    <dd class="font-medium text-text">IMIS v{{ version }} · {{ year }}</dd>
                </div>
            </dl>
        </div>

        <template #footer>
            <Button @click="$emit('close')">Got it</Button>
        </template>
    </Modal>
</template>
