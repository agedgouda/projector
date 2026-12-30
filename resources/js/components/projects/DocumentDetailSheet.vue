<script setup lang="ts">
import CommentSection from '@/components/comments/CommentSection.vue';
import ConfirmDeleteModal from '@/components/ConfirmDeleteModal.vue';
import DateField from '@/components/DateField.vue';
import EmailTrail from '@/components/emails/EmailTrail.vue';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useDocumentEditor } from '@/composables/useDocumentEditor';
import { mergeAssigneeOptions, mergeMentionableUsers } from '@/lib/assignees';
import {
    PRIORITY_LABELS,
    kanbanDotClasses,
    priorityDotClasses,
} from '@/lib/constants';
import { saveDocument } from '@/lib/saveDocument';
import { formatTimestampMdy } from '@/lib/utils';
import projectDocumentsRoutes from '@/routes/projects/documents/index';
import { router, usePage } from '@inertiajs/vue3';
import { EditorContent } from '@tiptap/vue-3';
import axios from 'axios';
import {
    Bold,
    Clock,
    Italic,
    List,
    ListOrdered,
    Paperclip,
    Plus,
    Trash2,
    X,
} from '@lucide/vue';
import { computed, nextTick, reactive, ref, useTemplateRef, watch } from 'vue';
import { toast } from 'vue-sonner';

const props = withDefaults(
    defineProps<{
        open: boolean;
        // Required in 'edit' mode (an existing document to show); absent in 'create' mode, where
        // this sheet instead renders a draft form and posts a brand-new one on submit.
        document?: UIProjectDocument;
        reprocessableTypes: Set<string>;
        aiProcessedParentIds: Set<string>;
        mode?: 'edit' | 'create';
        // Only meaningful in 'create' mode — there's no document.project_id yet to resolve it
        // from.
        projectId?: string;
        // Saves fields on the shown document (see saveDocument()) and resolves whether it
        // worked. Required in 'edit' mode.
        save?: (fields: Record<string, unknown>) => Promise<boolean>;
    }>(),
    {
        mode: 'edit',
    },
);

const emit = defineEmits<{
    // Standard V-Model for the Sheet
    (e: 'update:open', val: boolean): void;

    // A task was created (create mode only) — the caller patches it into whatever local
    // list/board is showing rather than reloading.
    (e: 'created', document: UIProjectDocument): void;

    // The new reprocessing action
    (e: 'handleReprocess', id: string | number): void;

    // Run a user-chosen protocol- or AI-template-driven transition
    (
        e: 'handleTransition',
        id: string | number,
        payload: {
            toKey?: string;
            aiTemplateId: number;
            singleOutput?: boolean;
        },
    ): void;

    // A comment was posted or deleted. `document.comments` isn't always a live Inertia prop
    // (see CommentSection.vue's own `changed` emit), so the caller needs to know to re-fetch it.
    (e: 'comments-changed', id: string | number): void;
}>();
const page = usePage<AppPageProps>();

// The project page doesn't send comments with its documents (they'd be a large share of the
// page for threads almost nobody opens), so the sheet fetches the shown document's own
// thread itself. Falls back to whatever `document.comments` the caller already has (the
// Dashboard still sends them) until the fetch lands.
const fetchedComments = ref<Comment[] | null>(null);
const shownDocumentId = computed(() =>
    props.mode === 'create' ? null : (props.document?.id ?? null),
);

const loadComments = async (documentId: string | number) => {
    let comments: Comment[];
    try {
        const { data } = await axios.get<{ comments: Comment[] }>('/comments', {
            params: { type: 'document', id: documentId },
        });
        comments = data.comments;
    } catch {
        comments = props.document?.comments ?? [];
    }
    if (String(shownDocumentId.value) === String(documentId)) {
        fetchedComments.value = comments;
    }
};

watch(
    shownDocumentId,
    (documentId) => {
        fetchedComments.value = null;
        if (documentId !== null) void loadComments(documentId);
    },
    { immediate: true },
);

const shownComments = computed(
    () => fetchedComments.value ?? props.document?.comments ?? null,
);

const handleCommentsChanged = (documentId: string | number) => {
    void loadComments(documentId);
    emit('comments-changed', documentId);
};

const currentProject = computed(
    () => (page.props as any).currentProject as Project | null,
);

// currentProject is only set on the single-project page — on the Dashboard, tasks from
// many projects share this same sheet, so resolve the owning project (and its columns)
// from the document itself instead. In create mode there's no document yet, so `projectId`
// is the only source — same lookup either way, just a different id source.
const allProjects = computed(
    () => (page.props as any).projects as Project[] | undefined,
);
const targetProjectId = computed(() =>
    props.mode === 'create' ? props.projectId : props.document?.project_id,
);
const documentProject = computed(
    () =>
        allProjects.value?.find((p) => p.id === targetProjectId.value) ??
        currentProject.value,
);
const columns = computed(() => documentProject.value?.kanban_columns ?? []);

// Draft state for create mode — mirrors Documents/Create.vue's own form fields/defaults.
// Staged locally and only sent to the server once "Create Task" is clicked, unlike edit
// mode's per-field autosave (`handleUpdate` below writes here instead of emitting
// `save` when `mode === 'create'`).
const draft = reactive({
    name: '',
    content: '',
    assignee_id: 'unassigned' as string,
    due_at: '' as string,
    start_at: '' as string,
    external_due_at: '' as string,
    priority: 'low',
    task_status: 'todo',
    custom_prompt: '' as string,
    category_ids: [] as string[],
});

// Resolves a field's current displayed value from the draft in create mode, or from the
// document in edit mode — lets the Assignee/Due Date/Status/Priority section below share one
// template between both modes instead of duplicating it.
const fieldValue = (field: keyof typeof draft, fallback: unknown = null) => {
    if (props.mode === 'create') return draft[field];
    return (
        (props.document as unknown as Record<string, unknown> | undefined)?.[
            field
        ] ?? fallback
    );
};

const currentColumn = computed(() =>
    columns.value.find(
        (c) => c.key === (fieldValue('task_status', 'todo') as string),
    ),
);

const usesExternalDueDates = computed(
    () => (page.props as any).orgMembership?.uses_external_due_dates ?? false,
);
const usesTaskStartDates = computed(
    () => (page.props as any).orgMembership?.uses_task_start_dates ?? false,
);
// Events (opened from the calendar) aren't tasks: no assignee, status or priority, a Start and
// End Date in place of the task dates, and a single tag (DocumentController::updateAttributes()
// caps events at one).
const isEvent = computed(
    () => props.mode !== 'create' && props.document?.type === 'event',
);

// A task that waits on another starts the day that one ends, so its start date is set by the
// chain, not by hand (the server rejects direct edits too — see StartDateFollowsPredecessor).
const isStartLocked = computed(
    () =>
        props.mode !== 'create' &&
        !isEvent.value &&
        usesTaskStartDates.value &&
        !!props.document?.predecessor_id,
);

// --- Task links (what this task waits on / what follows it) ---
// Only for tasks in orgs that track start dates. Options come from the server so they're
// always the project's full task list minus anything that would create a loop.
type TaskSummary = { id: string; name: string };
type TaskLinks = {
    predecessor: TaskSummary | null;
    followers: TaskSummary[];
    predecessor_options: TaskSummary[];
    follower_options: TaskSummary[];
};
const showLinks = computed(
    () =>
        props.mode !== 'create' &&
        !isEvent.value &&
        usesTaskStartDates.value &&
        !!props.document,
);
const links = ref<TaskLinks | null>(null);
const loadLinks = async () => {
    if (!showLinks.value || !props.document) {
        links.value = null;
        return;
    }
    try {
        const { data } = await axios.get<TaskLinks>(
            projectDocumentsRoutes.links.url({
                project: String(props.document.project_id),
                document: String(props.document.id),
            }),
        );
        links.value = data;
    } catch {
        links.value = null;
    }
};
watch(
    () => [props.open, props.document?.id, props.document?.predecessor_id],
    () => {
        if (props.open) void loadLinks();
    },
    { immediate: true },
);
const setPredecessor = async (taskId: string | null) => {
    await props.save?.({ predecessor_id: taskId });
    await loadLinks();
};
// A follower is a different document, so it's saved directly rather than through `save`
// (which only saves the one shown); every open board/list picks it up from saveDocument's
// DOCUMENTS_SAVED_EVENT.
const setFollower = async (taskId: string, predecessorId: string | null) => {
    if (!props.document) return;
    await saveDocument(
        String(props.document.project_id),
        taskId,
        { predecessor_id: predecessorId },
        { apply: () => {} },
    );
    await loadLinks();
};

// Assignee + Due Date, plus whichever optional date fields the org tracks. Four fields wrap
// into two rows of two rather than squeezing four columns into the sheet. Events show just
// Start and End Date.
const dateGridColumns = computed(() => {
    if (isEvent.value) return 'grid-cols-2';
    const count =
        2 +
        (usesExternalDueDates.value ? 1 : 0) +
        (usesTaskStartDates.value ? 1 : 0);
    return count === 3 ? 'grid-cols-3' : 'grid-cols-2';
});

// Same merge as every other assignee picker in the app (DocumentSidebar.vue, TaskReportTable.vue)
// — matches on a real user id or an `inv:`-prefixed pending-invitation id.
const assigneeValue = computed(() => {
    if (props.mode === 'create') return draft.assignee_id;
    if (props.document?.pending_assignee_invitation_id)
        return `inv:${props.document.pending_assignee_invitation_id}`;
    return props.document?.assignee_id?.toString() ?? 'unassigned';
});
const assigneeOptions = computed(() =>
    mergeAssigneeOptions(
        documentProject.value?.client?.organization?.users,
        documentProject.value?.client?.organization?.invitations,
    ),
);
const assigneeLabel = computed(() => {
    if (props.mode === 'create') {
        if (assigneeValue.value === 'unassigned') return 'Unassigned';
        return (
            assigneeOptions.value.find((o) => o.value === assigneeValue.value)
                ?.label ?? 'Unassigned'
        );
    }
    if (props.document?.assignee) return props.document.assignee.name;
    if (props.document?.pending_assignee) {
        return (
            assigneeOptions.value.find((o) => o.value === assigneeValue.value)
                ?.label ?? 'Pending'
        );
    }
    return 'Unassigned';
});

const mentionableUsers = computed(() =>
    mergeMentionableUsers(
        documentProject.value?.client?.organization?.users,
        documentProject.value?.client?.organization?.invitations,
    ),
);

// The task family's full tag catalog (see Project::familyCategories()) — tags already
// applied to this task never show up again as an "add" option. In create mode, "applied"
// means staged in `draft.category_ids` rather than persisted on a document.
const appliedCategories = computed(() => {
    if (props.mode === 'create') {
        return (documentProject.value?.categories ?? []).filter((c) =>
            draft.category_ids.includes(c.id),
        );
    }
    return props.document?.categories ?? [];
});
const availableTagsToAdd = computed(() => {
    const appliedIds = new Set(appliedCategories.value.map((c) => c.id));
    return (documentProject.value?.categories ?? []).filter(
        (c) => !appliedIds.has(c.id),
    );
});
const addTag = (category: CategoryDef) => {
    if (props.mode === 'create') {
        draft.category_ids = [...draft.category_ids, category.id];
        return;
    }
    // An event holds one tag, so picking another replaces it rather than adding a second.
    void props.save?.({
        category_ids: isEvent.value
            ? [category.id]
            : [
                  ...(props.document!.categories ?? []).map((c) => c.id),
                  category.id,
              ],
    });
};
const removeTag = (category: CategoryDef) => {
    if (props.mode === 'create') {
        draft.category_ids = draft.category_ids.filter(
            (id) => id !== category.id,
        );
        return;
    }
    void props.save?.({
        category_ids: (props.document!.categories ?? [])
            .filter((c) => c.id !== category.id)
            .map((c) => c.id),
    });
};

// Staged locally rather than saved on every keystroke (contrast InlineDocumentForm.vue's
// editor, which writes through to its Inertia form field immediately) — this sheet's content is
// always live/persisted data, not a draft form, so edits shouldn't reach the server until Save
// is actually clicked.
const draftContent = ref(props.document?.content ?? '');
const isContentDirty = computed(
    () => draftContent.value !== (props.document?.content ?? ''),
);

// Same useDocumentEditor composable as every other rich-text field in the app (comments,
// document create/edit forms) — configuring Tiptap in exactly one place means a change
// there (extensions, upload handling, mention behavior) reaches this sheet too. In create
// mode there's no saved document to compare against — the editor writes
// straight into `draft.content`, submitted whole once "Create Task" is clicked.
const { editor, triggerUpload } = useDocumentEditor(
    () => (props.mode === 'create' ? draft.content : props.document?.content),
    (html) => {
        if (props.mode === 'create') {
            draft.content = html;
            if (errors.content) errors.content = undefined;
        } else {
            draftContent.value = html;
        }
    },
    mentionableUsers,
    // Getter, not a snapshot — this sheet is reused across many different documents (and,
    // on the Dashboard, documents from different projects) without remounting, so uploads
    // need to target whichever document is actually showing right now.
    () => documentProject.value?.id,
);

// Resets the draft when a different document is opened in this same (reused) sheet, and when a
// save's answer brings back the stored content.
watch(
    () => props.document?.content,
    (val) => {
        draftContent.value = val ?? '';
    },
);

const isSavingContent = ref(false);

const saveContent = async () => {
    isSavingContent.value = true;
    await props.save?.({ content: draftContent.value });
    isSavingContent.value = false;
};

const cancelContentEdit = () => {
    draftContent.value = props.document?.content ?? '';
    editor.value?.commands.setContent(draftContent.value, {
        emitUpdate: false,
    });
};

const isEditingName = ref(false);
const draftName = ref(props.document?.name ?? '');
const isSavingName = ref(false);
const nameInput = useTemplateRef('nameInput');
const createNameInput = useTemplateRef('createNameInput');
// True when saving would be a no-op (untouched, or trimmed down to nothing) — drives the
// Save button's disabled state.
const isNameUnchanged = computed(
    () =>
        draftName.value.trim() === props.document?.name ||
        !draftName.value.trim(),
);

// A <textarea> (not <input>) so a long title wraps instead of silently scrolling the caret
// out of view — a single-line input left the start of a long title unreadable while editing.
// Auto-grows to fit its content since it's standing in for a heading, not a fixed-size field.
// Shared by both the edit-mode name input and the create-mode name textarea below.
const resizeTextareaEl = (el: HTMLTextAreaElement | null) => {
    if (!el) return;
    el.style.height = 'auto';
    el.style.height = `${el.scrollHeight}px`;
};
const resizeNameInput = () => resizeTextareaEl(nameInput.value);
const resizeCreateNameInput = () => resizeTextareaEl(createNameInput.value);

const startEditingName = async () => {
    draftName.value = props.document?.name ?? '';
    isEditingName.value = true;
    await nextTick();
    nameInput.value?.focus();
    nameInput.value?.select();
    resizeNameInput();
};

const cancelEditingName = () => {
    draftName.value = props.document?.name ?? '';
    isEditingName.value = false;
};

const saveName = async () => {
    if (isSavingName.value) {
        return;
    }

    // Pressing Enter with nothing changed isn't an error — just close the input, same as Cancel.
    if (isNameUnchanged.value) {
        isEditingName.value = false;
        return;
    }

    isSavingName.value = true;
    const saved = await props.save?.({ name: draftName.value.trim() });
    isSavingName.value = false;

    if (saved) {
        isEditingName.value = false;
    }
};

// Delete — same ConfirmDeleteModal + confirmDeletion() shape as Documents/Show.vue's own
// delete flow (see useDocumentForm.ts), including using a real Inertia router.delete() rather
// than a JSON save like every edit in this file: unlike an edit, a
// deleted task shouldn't stay visible anywhere, so the normal fresh-props reload this triggers
// is exactly what's wanted — it's what makes the task disappear from the Kanban board/report
// underneath (and, since documentsById/selectedDocument are both derived from that same
// localKanbanData, is also what closes this sheet on its own, no extra event needed).
const isDeleting = ref(false);
const isDeleteModalOpen = ref(false);

const confirmDeletion = () => {
    if (!documentProject.value) return;

    isDeleting.value = true;
    const url = projectDocumentsRoutes.destroy({
        project: documentProject.value.id,
        document: String(props.document!.id),
    }).url;

    router.delete(url, {
        onSuccess: () => {
            toast.success('Document deleted');
        },
        onFinish: () => {
            isDeleting.value = false;
            isDeleteModalOpen.value = false;
        },
    });
};

// Create mode: posts the whole staged draft at once via plain axios (not an Inertia visit —
// see DocumentController::store()'s own X-Inertia check) so the caller gets the created
// document back to patch into local state instead of a full-page redirect/reload.
const isCreatingTask = ref(false);

// Below-field validation messages — same "text-[10px] font-bold text-red-500 uppercase"
// pattern InlineDocumentForm.vue uses for this same name/content pair (see
// Documents/Create.vue), rather than a toast, so a required field left empty reads the same
// way here as it does on the full-page create form. Keyed generically (not just
// name/content) so a 422 response's other field errors (a rare case — Select/date inputs
// always produce a valid value) surface the same way instead of silently falling back to
// nothing.
const errors = reactive<Record<string, string | undefined>>({});

// content is required server-side, but Tiptap's own "nothing typed" output is `<p></p>` —
// non-empty as a string, so a plain trim() wouldn't catch it. Stripping tags first is what
// makes an untouched or fully-cleared editor register as empty here.
const isContentEmpty = (html: string) =>
    html.replace(/<[^>]*>/g, '').trim().length === 0;

watch(
    () => draft.name,
    () => {
        if (errors.name) errors.name = undefined;
    },
);

const createTask = async () => {
    if (props.mode !== 'create' || !props.projectId || isCreatingTask.value) {
        return;
    }

    const trimmedName = draft.name.trim();
    errors.name = trimmedName ? undefined : 'Task name is required.';
    errors.content = isContentEmpty(draft.content)
        ? 'Content is required.'
        : undefined;

    if (errors.name || errors.content) {
        return;
    }

    isCreatingTask.value = true;
    try {
        const response = await axios.post(
            projectDocumentsRoutes.store.url({ project: props.projectId }),
            {
                name: trimmedName,
                type: 'task',
                content: draft.content,
                priority: draft.priority,
                task_status: draft.task_status,
                due_at: draft.due_at || null,
                start_at: draft.start_at || null,
                external_due_at: draft.external_due_at || null,
                assignee_id: draft.assignee_id,
                custom_prompt: draft.custom_prompt || null,
                category_ids: draft.category_ids,
            },
        );
        toast.success('Task created');
        emit('created', response.data);
        emit('update:open', false);
    } catch (err) {
        if (axios.isAxiosError(err) && err.response?.status === 422) {
            const serverErrors = (err.response.data?.errors ?? {}) as Record<
                string,
                string[] | string
            >;
            Object.entries(serverErrors).forEach(([field, messages]) => {
                errors[field] = Array.isArray(messages)
                    ? messages[0]
                    : messages;
            });
            // Only name and content have inline error slots; anything else (e.g. a start
            // date after the due date) would otherwise fail silently.
            const otherField = Object.keys(serverErrors).find(
                (field) => field !== 'name' && field !== 'content',
            );
            if (otherField && errors[otherField]) {
                toast.error(errors[otherField]);
            }
        } else {
            toast.error('Could not create the task.');
        }
    } finally {
        isCreatingTask.value = false;
    }
};

const formatDate = formatTimestampMdy;

// `document.type` is a raw catalog key (e.g. "task", "action_items"), not already a display
// label — used only for the delete confirmation's title ("Delete Task", not "Delete
// action_items").
const documentTypeLabel = computed(() =>
    (props.document?.type ?? '')
        .split('_')
        .filter(Boolean)
        .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
        .join(' '),
);

/**
 * We use 'any' for value here to accept the broad 'AcceptableValue' type coming from the Select
 * components.
 */
const handleUpdate = (field: string, value: any) => {
    // Create mode has no document to PATCH yet — every field just stages into `draft`,
    // submitted whole by createTask() above. Kept as the raw Select/input value (not
    // parsed/nulled the way the edit-mode branch below does) since DocumentController::store()
    // (via StoreDocumentRequest::prepareForValidation()) already accepts assignee_id in this
    // same raw "unassigned" / numeric-id / "inv:{id}" shape.
    if (props.mode === 'create') {
        (draft as unknown as Record<string, unknown>)[field] = value;
        return;
    }

    void props.save?.({ [field]: value });
};
</script>

<template>
    <Sheet :open="open" @update:open="(val) => emit('update:open', val)">
        <SheetContent
            class="overflow-y-auto border-l border-gray-100 bg-white pr-12 pl-12 shadow-2xl sm:max-w-[720px] dark:border-gray-800 dark:bg-[hsl(222_47%_6%)] dark:text-white"
        >
            <Button
                v-if="mode !== 'create' && document"
                type="button"
                variant="ghost"
                size="icon"
                class="absolute top-4 right-12 flex h-8 w-8 items-center justify-center p-0 text-slate-400 hover:bg-red-50 hover:text-red-600"
                @click="isDeleteModalOpen = true"
            >
                <Trash2 class="h-4 w-4" />
            </Button>

            <template v-if="document || mode === 'create'">
                <div class="mt-8 space-y-10">
                    <SheetHeader class="space-y-0.5 p-0 text-left">
                        <template v-if="mode === 'create'">
                            <SheetTitle
                                class="mt-5 border-b-2 border-gray-200 pb-1 text-xl leading-tight font-bold text-gray-900 dark:border-gray-700 dark:text-white"
                            >
                                <textarea
                                    ref="createNameInput"
                                    v-model="draft.name"
                                    rows="1"
                                    placeholder="Task name"
                                    class="w-full resize-none overflow-hidden bg-transparent text-xl leading-tight font-bold text-gray-900 placeholder:text-gray-400 focus:outline-none dark:text-white"
                                    @input="resizeCreateNameInput"
                                />
                            </SheetTitle>
                            <p
                                v-if="errors.name"
                                class="text-[10px] font-bold text-red-500 uppercase"
                            >
                                {{ errors.name }}
                            </p>
                        </template>
                        <template v-else>
                            <SheetTitle
                                class="mt-5 border-b-2 pb-1 text-xl leading-tight font-bold text-gray-900 dark:text-white"
                                :class="
                                    isEditingName
                                        ? 'border-projector-primary-500'
                                        : 'border-gray-200 dark:border-gray-700'
                                "
                            >
                                <textarea
                                    v-if="isEditingName"
                                    ref="nameInput"
                                    v-model="draftName"
                                    rows="1"
                                    :disabled="isSavingName"
                                    class="w-full resize-none overflow-hidden bg-transparent text-xl leading-tight font-bold text-gray-900 focus:outline-none dark:text-white"
                                    @input="resizeNameInput"
                                    @keydown.enter.prevent="saveName"
                                    @keydown.escape.prevent="cancelEditingName"
                                />
                                <span
                                    v-else
                                    class="cursor-pointer rounded transition-colors hover:bg-gray-100 dark:hover:bg-white/5"
                                    @click="startEditingName"
                                    >{{ document?.name }}</span
                                >
                            </SheetTitle>
                            <div
                                v-if="isEditingName"
                                class="flex justify-end gap-2"
                            >
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    :disabled="isSavingName"
                                    class="h-8 text-[10px] font-black tracking-widest uppercase"
                                    @click="cancelEditingName"
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    :disabled="isNameUnchanged || isSavingName"
                                    class="h-8 bg-projector-primary-600 text-[10px] font-black tracking-widest uppercase hover:bg-projector-primary-700"
                                    @click="saveName"
                                >
                                    {{ isSavingName ? 'Saving…' : 'Save' }}
                                </Button>
                            </div>
                            <div
                                v-else
                                class="flex items-center justify-between text-[9px] font-black tracking-widest text-gray-400 uppercase"
                            >
                                <span class="flex items-center gap-1.5">
                                    <Clock class="h-3 w-3" /> Updated
                                    {{ formatDate(document!.updated_at) }}
                                </span>
                                <span
                                    class="cursor-pointer"
                                    @click="startEditingName"
                                    >Click To Edit</span
                                >
                            </div>
                        </template>
                    </SheetHeader>

                    <section>
                        <div class="space-y-6">
                            <div
                                :class="[
                                    'grid gap-x-12 gap-y-6',
                                    dateGridColumns,
                                ]"
                            >
                                <div
                                    v-if="!isEvent"
                                    class="flex h-8 items-center justify-between border-b border-gray-200/50 pb-2"
                                >
                                    <span
                                        class="text-[11px] font-medium text-gray-500"
                                        >Assignee</span
                                    >
                                    <Select
                                        :model-value="assigneeValue"
                                        @update:model-value="
                                            (val) =>
                                                handleUpdate('assignee_id', val)
                                        "
                                    >
                                        <SelectTrigger
                                            class="h-auto w-auto rounded-md border-none bg-transparent p-0 px-2 py-1 shadow-none transition-all outline-none hover:bg-gray-200/50"
                                        >
                                            <span
                                                class="text-[10px] font-black tracking-wider text-gray-700 uppercase"
                                                >{{ assigneeLabel }}</span
                                            >
                                        </SelectTrigger>
                                        <SelectContent
                                            align="end"
                                            class="min-w-[160px]"
                                        >
                                            <SelectItem
                                                value="unassigned"
                                                class="text-[10px] font-bold text-gray-400 uppercase"
                                                >Unassigned</SelectItem
                                            >
                                            <SelectItem
                                                v-for="option in assigneeOptions"
                                                :key="option.value"
                                                :value="option.value"
                                                class="text-[10px] font-bold uppercase"
                                            >
                                                {{ option.label }}
                                            </SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>

                                <div
                                    v-if="usesTaskStartDates || isEvent"
                                    class="flex min-h-8 items-center justify-between border-b border-gray-200/50 pb-2"
                                    :title="
                                        isStartLocked
                                            ? 'Starts when the task it waits on ends'
                                            : undefined
                                    "
                                >
                                    <span
                                        class="text-[11px] font-medium text-gray-500"
                                        >Start Date</span
                                    >
                                    <DateField
                                        :model-value="
                                            fieldValue('start_at')
                                                ? (
                                                      fieldValue(
                                                          'start_at',
                                                      ) as string
                                                  ).slice(0, 10)
                                                : ''
                                        "
                                        align="end"
                                        :disabled="isStartLocked"
                                        icon-class="h-3.5 w-3.5 text-gray-400"
                                        trigger-class="text-[10px] font-black tracking-wider text-gray-700 uppercase"
                                        @update:model-value="
                                            (val) =>
                                                handleUpdate('start_at', val)
                                        "
                                    />
                                </div>

                                <div
                                    class="flex min-h-8 items-center justify-between border-b border-gray-200/50 pb-2"
                                >
                                    <span
                                        class="text-[11px] font-medium text-gray-500"
                                    >
                                        <template v-if="isEvent"
                                            >End Date</template
                                        >
                                        <template
                                            v-else-if="usesExternalDueDates"
                                            >Internal<br />Due Date</template
                                        >
                                        <template v-else>Due Date</template>
                                    </span>
                                    <DateField
                                        :model-value="
                                            fieldValue('due_at')
                                                ? (
                                                      fieldValue(
                                                          'due_at',
                                                      ) as string
                                                  ).slice(0, 10)
                                                : ''
                                        "
                                        align="end"
                                        icon-class="h-3.5 w-3.5 text-gray-400"
                                        trigger-class="text-[10px] font-black tracking-wider text-gray-700 uppercase"
                                        @update:model-value="
                                            (val) => handleUpdate('due_at', val)
                                        "
                                    />
                                </div>

                                <div
                                    v-if="usesExternalDueDates && !isEvent"
                                    class="flex min-h-8 items-center justify-between border-b border-gray-200/50 pb-2"
                                >
                                    <span
                                        class="text-[11px] font-medium text-gray-500"
                                        >External<br />Due Date</span
                                    >
                                    <DateField
                                        :model-value="
                                            fieldValue('external_due_at')
                                                ? (
                                                      fieldValue(
                                                          'external_due_at',
                                                      ) as string
                                                  ).slice(0, 10)
                                                : ''
                                        "
                                        align="end"
                                        icon-class="h-3.5 w-3.5 text-gray-400"
                                        trigger-class="text-[10px] font-black tracking-wider text-gray-700 uppercase"
                                        @update:model-value="
                                            (val) =>
                                                handleUpdate(
                                                    'external_due_at',
                                                    val,
                                                )
                                        "
                                    />
                                </div>
                            </div>

                            <div
                                v-if="!isEvent"
                                class="grid grid-cols-2 gap-x-12 gap-y-6"
                            >
                                <div
                                    class="flex h-8 items-center justify-between border-b border-gray-200/50 pb-2"
                                >
                                    <span
                                        class="text-[11px] font-medium text-gray-500"
                                        >Status</span
                                    >
                                    <Select
                                        :model-value="
                                            fieldValue(
                                                'task_status',
                                                'todo',
                                            ) as string
                                        "
                                        @update:model-value="
                                            (val) =>
                                                handleUpdate('task_status', val)
                                        "
                                    >
                                        <SelectTrigger
                                            class="h-auto w-auto rounded-md border-none bg-transparent p-0 px-2 py-1 shadow-none transition-all outline-none hover:bg-gray-200/50"
                                        >
                                            <div
                                                class="flex items-center gap-2"
                                            >
                                                <span
                                                    class="text-[10px] font-black tracking-wider text-gray-700 uppercase"
                                                    ><SelectValue
                                                /></span>
                                                <div
                                                    :class="[
                                                        kanbanDotClasses[
                                                            currentColumn?.color ??
                                                                'slate'
                                                        ],
                                                        'h-2 w-2 rounded-full',
                                                    ]"
                                                ></div>
                                            </div>
                                        </SelectTrigger>
                                        <SelectContent align="end">
                                            <SelectItem
                                                v-for="column in columns"
                                                :key="column.key"
                                                :value="column.key"
                                                class="text-[10px] font-black uppercase"
                                            >
                                                <div
                                                    class="flex w-24 items-center justify-between"
                                                >
                                                    {{ column.label }}
                                                    <div
                                                        :class="[
                                                            kanbanDotClasses[
                                                                column.color ??
                                                                    'slate'
                                                            ],
                                                            'h-2 w-2 rounded-full',
                                                        ]"
                                                    ></div>
                                                </div>
                                            </SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>

                                <div
                                    class="flex h-8 items-center justify-between border-b border-gray-200/50 pb-2"
                                >
                                    <span
                                        class="text-[11px] font-medium text-gray-500"
                                        >Priority</span
                                    >
                                    <Select
                                        :model-value="
                                            fieldValue(
                                                'priority',
                                                'low',
                                            ) as string
                                        "
                                        @update:model-value="
                                            (val) =>
                                                handleUpdate('priority', val)
                                        "
                                    >
                                        <SelectTrigger
                                            class="h-auto w-auto rounded-md border-none bg-transparent p-0 px-2 py-1 shadow-none transition-all outline-none hover:bg-gray-200/50"
                                        >
                                            <div
                                                class="flex items-center gap-2"
                                            >
                                                <span
                                                    class="text-[10px] font-black tracking-wider text-gray-700 uppercase"
                                                    ><SelectValue
                                                /></span>
                                                <div
                                                    :class="[
                                                        priorityDotClasses[
                                                            fieldValue(
                                                                'priority',
                                                                'low',
                                                            ) as string
                                                        ],
                                                        'h-2 w-2 rounded-full',
                                                    ]"
                                                ></div>
                                            </div>
                                        </SelectTrigger>
                                        <SelectContent align="end">
                                            <SelectItem
                                                v-for="(
                                                    label, key
                                                ) in PRIORITY_LABELS"
                                                :key="key"
                                                :value="key"
                                                class="text-[10px] font-black uppercase"
                                            >
                                                <div
                                                    class="flex w-24 items-center justify-between"
                                                >
                                                    {{ label }}
                                                    <div
                                                        :class="[
                                                            priorityDotClasses[
                                                                key
                                                            ],
                                                            'h-2 w-2 rounded-full',
                                                        ]"
                                                    ></div>
                                                </div>
                                            </SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>
                        </div>

                        <template v-if="showLinks && links">
                            <div class="mt-10 grid grid-cols-2 gap-x-12">
                                <div>
                                    <h4
                                        class="mb-4 text-[11px] font-black tracking-widest text-gray-400 uppercase"
                                    >
                                        Waits On
                                    </h4>
                                    <div
                                        class="flex flex-wrap items-center gap-2"
                                    >
                                        <button
                                            v-if="links.predecessor"
                                            type="button"
                                            :title="`Stop waiting on '${links.predecessor.name}'`"
                                            class="inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-gray-50 px-3 py-1 text-xs font-bold text-gray-700 hover:border-gray-300 dark:border-zinc-800 dark:bg-zinc-800/50 dark:text-gray-200"
                                            @click="setPredecessor(null)"
                                        >
                                            {{ links.predecessor.name }}
                                            <X class="h-3 w-3 text-gray-400" />
                                        </button>
                                        <Popover
                                            v-else-if="
                                                links.predecessor_options.length
                                            "
                                        >
                                            <PopoverTrigger as-child>
                                                <button
                                                    type="button"
                                                    title="Choose the task this one waits on"
                                                    class="flex h-6 w-6 items-center justify-center rounded-full border border-dashed border-gray-300 text-gray-400 hover:border-projector-primary-300 hover:text-projector-primary-600"
                                                >
                                                    <Plus class="h-3.5 w-3.5" />
                                                </button>
                                            </PopoverTrigger>
                                            <PopoverContent
                                                class="max-h-64 w-64 overflow-y-auto p-1"
                                                align="start"
                                            >
                                                <button
                                                    v-for="option in links.predecessor_options"
                                                    :key="option.id"
                                                    type="button"
                                                    class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-left text-xs font-bold text-gray-700 hover:bg-slate-100 dark:text-gray-200 dark:hover:bg-white/10"
                                                    @click="
                                                        setPredecessor(
                                                            option.id,
                                                        )
                                                    "
                                                >
                                                    {{ option.name }}
                                                </button>
                                            </PopoverContent>
                                        </Popover>
                                        <span
                                            v-else
                                            class="text-xs text-gray-400"
                                            >—</span
                                        >
                                    </div>
                                </div>

                                <div>
                                    <h4
                                        class="mb-4 text-[11px] font-black tracking-widest text-gray-400 uppercase"
                                    >
                                        Followed By
                                    </h4>
                                    <div
                                        class="flex flex-wrap items-center gap-2"
                                    >
                                        <button
                                            v-for="follower in links.followers"
                                            :key="follower.id"
                                            type="button"
                                            :title="`Unlink '${follower.name}'`"
                                            class="inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-gray-50 px-3 py-1 text-xs font-bold text-gray-700 hover:border-gray-300 dark:border-zinc-800 dark:bg-zinc-800/50 dark:text-gray-200"
                                            @click="
                                                setFollower(follower.id, null)
                                            "
                                        >
                                            {{ follower.name }}
                                            <X class="h-3 w-3 text-gray-400" />
                                        </button>
                                        <span
                                            v-if="
                                                !links.followers.length &&
                                                !links.follower_options.length
                                            "
                                            class="text-xs text-gray-400"
                                            >—</span
                                        >
                                        <Popover
                                            v-if="links.follower_options.length"
                                        >
                                            <PopoverTrigger as-child>
                                                <button
                                                    type="button"
                                                    title="Add a task that starts when this one ends"
                                                    class="flex h-6 w-6 items-center justify-center rounded-full border border-dashed border-gray-300 text-gray-400 hover:border-projector-primary-300 hover:text-projector-primary-600"
                                                >
                                                    <Plus class="h-3.5 w-3.5" />
                                                </button>
                                            </PopoverTrigger>
                                            <PopoverContent
                                                class="max-h-64 w-64 overflow-y-auto p-1"
                                                align="start"
                                            >
                                                <button
                                                    v-for="option in links.follower_options"
                                                    :key="option.id"
                                                    type="button"
                                                    class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-left text-xs font-bold text-gray-700 hover:bg-slate-100 dark:text-gray-200 dark:hover:bg-white/10"
                                                    @click="
                                                        setFollower(
                                                            option.id,
                                                            String(
                                                                document!.id,
                                                            ),
                                                        )
                                                    "
                                                >
                                                    {{ option.name }}
                                                </button>
                                            </PopoverContent>
                                        </Popover>
                                    </div>
                                </div>
                            </div>
                        </template>

                        <template v-if="documentProject">
                            <h4
                                class="mt-10 mb-4 text-[11px] font-black tracking-widest text-gray-400 uppercase"
                            >
                                Tags
                            </h4>
                            <div class="flex flex-wrap items-center gap-2">
                                <button
                                    v-for="category in appliedCategories"
                                    :key="category.id"
                                    type="button"
                                    :title="`Remove '${category.name}' tag`"
                                    class="inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-gray-50 px-3 py-1 text-xs font-bold text-gray-700 hover:border-gray-300 dark:border-zinc-800 dark:bg-zinc-800/50 dark:text-gray-200"
                                    @click="removeTag(category)"
                                >
                                    <span
                                        :class="[
                                            kanbanDotClasses[category.color],
                                            'h-2 w-2 shrink-0 rounded-full',
                                        ]"
                                    ></span>
                                    {{ category.name }}
                                </button>
                                <span
                                    v-if="
                                        !appliedCategories.length &&
                                        !availableTagsToAdd.length
                                    "
                                    class="text-xs text-gray-400"
                                    >—</span
                                >

                                <Popover v-if="availableTagsToAdd.length">
                                    <PopoverTrigger as-child>
                                        <button
                                            type="button"
                                            title="Add a tag"
                                            class="flex h-6 w-6 items-center justify-center rounded-full border border-dashed border-gray-300 text-gray-400 hover:border-projector-primary-300 hover:text-projector-primary-600"
                                        >
                                            <Plus class="h-3.5 w-3.5" />
                                        </button>
                                    </PopoverTrigger>
                                    <PopoverContent
                                        class="w-48 p-1"
                                        align="start"
                                    >
                                        <button
                                            v-for="category in availableTagsToAdd"
                                            :key="category.id"
                                            type="button"
                                            class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-left text-xs font-bold text-gray-700 hover:bg-slate-100 dark:text-gray-200 dark:hover:bg-white/10"
                                            @click="addTag(category)"
                                        >
                                            <span
                                                :class="[
                                                    kanbanDotClasses[
                                                        category.color
                                                    ],
                                                    'h-2 w-2 shrink-0 rounded-full',
                                                ]"
                                            ></span>
                                            {{ category.name }}
                                        </button>
                                    </PopoverContent>
                                </Popover>
                            </div>
                        </template>

                        <h4
                            class="mt-10 text-[11px] font-black tracking-widest text-gray-400 uppercase"
                        >
                            Content
                        </h4>
                        <div
                            class="document-detail-content mt-4 max-w-none overflow-hidden rounded-md border border-slate-200 transition-all focus-within:border-transparent focus-within:ring-2 focus-within:ring-projector-primary-500 dark:border-white/10 dark:bg-white/5"
                        >
                            <div
                                v-if="editor"
                                class="flex items-center gap-1 border-b border-slate-100 bg-slate-50/50 p-2 dark:border-white/10 dark:bg-white/5"
                            >
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="h-8 w-8 dark:text-slate-300"
                                    @click="
                                        editor
                                            .chain()
                                            .focus()
                                            .toggleBold()
                                            .run()
                                    "
                                    :class="{
                                        'bg-slate-200 dark:bg-white/20':
                                            editor.isActive('bold'),
                                    }"
                                >
                                    <Bold class="h-4 w-4" />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="h-8 w-8 dark:text-slate-300"
                                    @click="
                                        editor
                                            .chain()
                                            .focus()
                                            .toggleItalic()
                                            .run()
                                    "
                                    :class="{
                                        'bg-slate-200 dark:bg-white/20':
                                            editor.isActive('italic'),
                                    }"
                                >
                                    <Italic class="h-4 w-4" />
                                </Button>
                                <div
                                    class="mx-1 h-4 w-px bg-slate-200 dark:bg-white/20"
                                ></div>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="h-8 w-8 dark:text-slate-300"
                                    @click="
                                        editor
                                            .chain()
                                            .focus()
                                            .toggleBulletList()
                                            .run()
                                    "
                                    :class="{
                                        'bg-slate-200 dark:bg-white/20':
                                            editor.isActive('bulletList'),
                                    }"
                                >
                                    <List class="h-4 w-4" />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="h-8 w-8 dark:text-slate-300"
                                    @click="
                                        editor
                                            .chain()
                                            .focus()
                                            .toggleOrderedList()
                                            .run()
                                    "
                                    :class="{
                                        'bg-slate-200 dark:bg-white/20':
                                            editor.isActive('orderedList'),
                                    }"
                                >
                                    <ListOrdered class="h-4 w-4" />
                                </Button>
                                <div
                                    class="mx-1 h-4 w-px bg-slate-200 dark:bg-white/20"
                                ></div>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="h-8 w-8 dark:text-slate-300"
                                    @click="triggerUpload"
                                >
                                    <Paperclip class="h-4 w-4" />
                                </Button>
                            </div>
                            <editor-content :editor="editor" />
                        </div>
                        <p
                            v-if="mode === 'create' && errors.content"
                            class="pt-1 text-[10px] font-bold text-red-500 uppercase"
                        >
                            {{ errors.content }}
                        </p>
                        <div class="mt-3 flex justify-end gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                :disabled="
                                    mode === 'create'
                                        ? isCreatingTask
                                        : !isContentDirty || isSavingContent
                                "
                                class="h-8 text-[10px] font-black tracking-widest uppercase"
                                @click="
                                    mode === 'create'
                                        ? emit('update:open', false)
                                        : cancelContentEdit()
                                "
                            >
                                Cancel
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                :disabled="
                                    mode === 'create'
                                        ? isCreatingTask
                                        : !isContentDirty || isSavingContent
                                "
                                class="h-8 bg-projector-primary-600 text-[10px] font-black tracking-widest uppercase hover:bg-projector-primary-700"
                                @click="
                                    mode === 'create'
                                        ? createTask()
                                        : saveContent()
                                "
                            >
                                {{
                                    (
                                        mode === 'create'
                                            ? isCreatingTask
                                            : isSavingContent
                                    )
                                        ? 'Saving…'
                                        : 'Save'
                                }}
                            </Button>
                        </div>

                        <div
                            v-if="mode !== 'create' && !isEvent"
                            class="mt-10 border-t border-gray-100 pt-8 dark:border-gray-800"
                        >
                            <h4
                                class="mb-4 text-[11px] font-black tracking-widest text-gray-400 uppercase"
                            >
                                Emails
                            </h4>
                            <EmailTrail
                                :project-id="String(document!.project_id)"
                                :document-id="document!.id"
                            />
                        </div>

                        <div
                            v-if="mode !== 'create'"
                            class="mt-10 border-t border-gray-100 pt-8 dark:border-gray-800"
                        >
                            <h4
                                class="mb-4 text-[11px] font-black tracking-widest text-gray-400 uppercase"
                            >
                                Discussion
                            </h4>
                            <CommentSection
                                v-if="shownComments"
                                :comments="shownComments"
                                commentable-type="document"
                                :commentable-id="document!.id"
                                :mentionable-users="mentionableUsers"
                                :project-id="String(document!.project_id)"
                                @changed="handleCommentsChanged(document!.id)"
                            />
                            <div v-else class="grid animate-pulse gap-3">
                                <div
                                    v-for="i in 2"
                                    :key="i"
                                    class="h-14 rounded-xl bg-gray-100 dark:bg-gray-800"
                                />
                            </div>
                        </div>
                    </section>
                </div>
            </template>
        </SheetContent>
    </Sheet>

    <ConfirmDeleteModal
        v-if="mode !== 'create' && document"
        :open="isDeleteModalOpen"
        :title="`Delete ${documentTypeLabel}`"
        :description="`Are you sure you want to delete '${document.name}'? This action cannot be undone.`"
        :loading="isDeleting"
        @confirm="confirmDeletion"
        @close="isDeleteModalOpen = false"
    />
</template>

<style scoped>
/* Same rich-content styling as DocumentContent.vue's own :deep() rules, kept in sync by
   hand since AI-generated HTML is injected via v-html and isn't part of the template
   during initial compilation in either place. */
.document-detail-content :deep(ol) {
    list-style-type: decimal;
    padding-left: 1.5rem;
    margin-top: 1rem;
    margin-bottom: 1rem;
}
.document-detail-content :deep(ol li) {
    margin-bottom: 0.5rem;
}
.document-detail-content :deep(ul) {
    list-style-type: disc;
    padding-left: 1.5rem;
}
.document-detail-content :deep(p) {
    margin-top: 1rem;
    margin-bottom: 1rem;
}
.document-detail-content :deep(h1),
.document-detail-content :deep(h2),
.document-detail-content :deep(h3),
.document-detail-content :deep(h4) {
    font-weight: 800;
    color: rgb(15 23 42);
    margin-top: 1.75rem;
    margin-bottom: 0.75rem;
}
:global(html.dark) .document-detail-content :deep(h1),
:global(html.dark) .document-detail-content :deep(h2),
:global(html.dark) .document-detail-content :deep(h3),
:global(html.dark) .document-detail-content :deep(h4) {
    color: rgb(241 245 249);
}
.document-detail-content :deep(h1) {
    font-size: 1.5rem;
}
.document-detail-content :deep(h2) {
    font-size: 1.25rem;
}
.document-detail-content :deep(h3) {
    font-size: 1.1rem;
}
.document-detail-content :deep(h4) {
    font-size: 1rem;
}
.document-detail-content :deep(strong) {
    font-weight: 700;
}
.document-detail-content :deep(table) {
    width: 100%;
    border-collapse: collapse;
    margin-top: 1rem;
    margin-bottom: 1rem;
}
.document-detail-content :deep(th),
.document-detail-content :deep(td) {
    border: 1px solid rgb(226 232 240);
    padding: 0.5rem 0.75rem;
    text-align: left;
    vertical-align: top;
}
.document-detail-content :deep(th) {
    font-weight: 700;
    background-color: rgb(248 250 252);
}
:global(html.dark) .document-detail-content :deep(th),
:global(html.dark) .document-detail-content :deep(td) {
    border-color: rgb(51 65 85);
}
:global(html.dark) .document-detail-content :deep(th) {
    background-color: rgb(30 41 59);
}
</style>
