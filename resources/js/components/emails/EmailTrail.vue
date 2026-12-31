<script setup lang="ts">
import { emailUploadError, useEmailDrop } from '@/composables/useEmailDrop';
import emailRoutes from '@/routes/projects/documents/emails';
import { ChevronDown, Download, Loader2, Mail, Paperclip } from '@lucide/vue';
import axios from 'axios';
import { ref, watch } from 'vue';
import { toast } from 'vue-sonner';

type EmailAddress = { name: string; email: string };
type TaskEmail = {
    id: number;
    subject: string;
    from: EmailAddress[];
    to: EmailAddress[];
    cc: EmailAddress[];
    sent_at: string | null;
    text: string;
    download_url: string;
    attachments: { name: string; size: number; url: string }[];
};

const props = defineProps<{
    projectId: string;
    documentId: string | number;
    readOnly?: boolean;
}>();

const emails = ref<TaskEmail[]>([]);
const isLoading = ref(true);
const isUploading = ref(false);
const openEmailId = ref<number | null>(null);

const routeArgs = () => ({
    project: props.projectId,
    document: String(props.documentId),
});

// The task sheet is reused across tasks without remounting, so an answer for a task that is no
// longer showing is dropped.
const isShowing = (documentId: string | number) =>
    String(props.documentId) === String(documentId);

const loadEmails = async () => {
    const documentId = props.documentId;
    emails.value = [];
    openEmailId.value = null;
    isLoading.value = true;
    try {
        const { data } = await axios.get<{ emails: TaskEmail[] }>(
            emailRoutes.index.url(routeArgs()),
        );
        if (isShowing(documentId)) emails.value = data.emails;
    } catch {
        if (isShowing(documentId)) toast.error('Could not load emails.');
    } finally {
        if (isShowing(documentId)) isLoading.value = false;
    }
};

watch(() => props.documentId, loadEmails, { immediate: true });

const addEmails = async (files: File[]) => {
    if (isUploading.value) return;

    const documentId = props.documentId;
    const url = emailRoutes.store.url(routeArgs());
    isUploading.value = true;

    for (const file of files) {
        const formData = new FormData();
        formData.append('file', file);
        try {
            const { data } = await axios.post<{ emails: TaskEmail[] }>(
                url,
                formData,
            );
            if (isShowing(documentId)) emails.value = data.emails;
            toast.success('Email added');
        } catch (error) {
            toast.error(emailUploadError(error));
        }
    }

    isUploading.value = false;
};

const { isDraggingEmail, chooseEmails, emailDropHandlers } = useEmailDrop(
    addEmails,
    () => !props.readOnly,
);

const people = (addresses: EmailAddress[]) =>
    addresses
        .map(({ name, email }) =>
            name && email ? `${name} <${email}>` : name || email,
        )
        .join(', ');

const sentAt = (date: string | null) =>
    date
        ? new Date(date).toLocaleString(undefined, {
              dateStyle: 'medium',
              timeStyle: 'short',
          })
        : '';

const fileSize = (bytes: number) =>
    bytes >= 1024 * 1024
        ? `${(bytes / (1024 * 1024)).toFixed(1)} MB`
        : `${Math.max(1, Math.round(bytes / 1024))} KB`;
</script>

<template>
    <div class="grid gap-3" v-on="emailDropHandlers">
        <div
            v-if="isLoading"
            class="h-14 animate-pulse rounded-xl bg-gray-100 dark:bg-gray-800"
        />

        <div
            v-for="email in emails"
            :key="email.id"
            class="overflow-hidden rounded-xl border border-slate-200 dark:border-slate-800"
        >
            <button
                type="button"
                class="flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-slate-50 dark:hover:bg-white/5"
                :aria-expanded="openEmailId === email.id"
                @click="
                    openEmailId = openEmailId === email.id ? null : email.id
                "
            >
                <Mail class="h-4 w-4 shrink-0 text-slate-400" />
                <span class="min-w-0 flex-1">
                    <span
                        class="block truncate text-sm font-bold text-slate-900 dark:text-slate-100"
                        >{{ email.subject }}</span
                    >
                    <span
                        class="block truncate text-xs text-slate-500 dark:text-slate-400"
                    >
                        {{ email.from[0]?.name || email.from[0]?.email }}
                        <template v-if="email.sent_at"
                            >· {{ sentAt(email.sent_at) }}</template
                        >
                    </span>
                </span>
                <Paperclip
                    v-if="email.attachments.length"
                    class="h-3.5 w-3.5 shrink-0 text-slate-400"
                />
                <ChevronDown
                    class="h-4 w-4 shrink-0 text-slate-400 transition-transform"
                    :class="{ 'rotate-180': openEmailId === email.id }"
                />
            </button>

            <div
                v-if="openEmailId === email.id"
                class="grid gap-4 border-t border-slate-200 px-4 py-4 text-sm text-slate-700 dark:border-slate-800 dark:text-slate-300"
            >
                <dl class="grid gap-1 text-xs break-words">
                    <div>
                        <dt class="inline font-bold">From:</dt>
                        <dd class="inline">{{ people(email.from) }}</dd>
                    </div>
                    <div v-if="email.to.length">
                        <dt class="inline font-bold">To:</dt>
                        <dd class="inline">{{ people(email.to) }}</dd>
                    </div>
                    <div v-if="email.cc.length">
                        <dt class="inline font-bold">Cc:</dt>
                        <dd class="inline">{{ people(email.cc) }}</dd>
                    </div>
                </dl>

                <p
                    class="max-h-96 overflow-y-auto leading-relaxed break-words whitespace-pre-wrap"
                >
                    {{ email.text || 'This email has no text.' }}
                </p>

                <div class="flex flex-wrap gap-2">
                    <a
                        v-for="attachment in email.attachments"
                        :key="attachment.url"
                        :href="attachment.url"
                        class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 px-3 py-1 text-xs font-bold hover:border-slate-300 dark:border-slate-700"
                    >
                        <Paperclip class="h-3 w-3" />
                        {{ attachment.name }} ({{ fileSize(attachment.size) }})
                    </a>
                    <a
                        :href="email.download_url"
                        class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 px-3 py-1 text-xs font-bold hover:border-slate-300 dark:border-slate-700"
                    >
                        <Download class="h-3 w-3" />
                        Original email
                    </a>
                </div>
            </div>
        </div>

        <button
            v-if="!readOnly"
            type="button"
            :disabled="isUploading"
            class="flex items-center justify-center gap-2 rounded-xl border-2 border-dashed px-4 py-4 text-xs font-medium transition-colors"
            :class="
                isDraggingEmail
                    ? 'border-projector-primary-500 bg-projector-primary-50 text-projector-primary-600 dark:bg-projector-primary-950'
                    : 'border-slate-200 text-slate-500 hover:border-slate-300 dark:border-slate-800 dark:text-slate-400'
            "
            @click="chooseEmails"
        >
            <Loader2 v-if="isUploading" class="h-4 w-4 animate-spin" />
            <Mail v-else class="h-4 w-4" />
            {{
                isUploading
                    ? 'Adding email…'
                    : 'Drop an email here, or click to choose one'
            }}
        </button>
        <p
            v-else-if="!isLoading && !emails.length"
            class="text-xs text-slate-400"
        >
            No emails
        </p>
    </div>
</template>
