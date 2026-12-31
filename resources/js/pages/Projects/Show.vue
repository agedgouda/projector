<script setup lang="ts">
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import AvailableRecordings from '@/pages/Projects/Partials/AvailableRecordings.vue';
import BrowserAudioCapture from '@/pages/Projects/Partials/BrowserAudioCapture.vue';
import ImportDocumentOptions from '@/pages/Projects/Partials/ImportDocumentOptions.vue';
import ImportTaskListOptions from '@/pages/Projects/Partials/ImportTaskListOptions.vue';
import { Deferred, router, usePage } from '@inertiajs/vue3';
import { onKeyStroke, useDebounceFn, useEventListener } from '@vueuse/core';
import axios from 'axios';
import { Mail, PlusIcon, RefreshCw, ShieldAlert, Upload } from '@lucide/vue';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import { toast } from 'vue-sonner';

import AppLayout from '@/layouts/AppLayout.vue';

import DocumentManager from '@/components/documents/DocumentManager.vue';
import { useKanbanBoard } from '@/composables/kanban/useKanbanBoard';
import { useAiProcessing } from '@/composables/useAiProcessing';
import { useDocumentActions } from '@/composables/useDocumentActions';
import { useEchoWatchdog } from '@/composables/useEchoWatchdog';
import { emailUploadError, useEmailDrop } from '@/composables/useEmailDrop';
import {
    BANNER_PRIORITY,
    useGlobalProcessingBanner,
} from '@/composables/useGlobalProcessingBanner';
import { useTaskListImportProgress } from '@/composables/useTaskListImportProgress';
import {
    ACTION_ITEMS_KEY,
    INTAKE_KEY,
    reprocessDescription,
    useWorkflow,
} from '@/composables/useWorkflow';
import { isAsyncImportedDocument } from '@/lib/documentTypes';
import {
    DOCUMENTS_SAVED_EVENT,
    saveDocument,
    type DocumentsSavedDetail,
} from '@/lib/saveDocument';
import { setPersistentCookie } from '@/lib/utils';
import projectDocumentsRoutes from '@/routes/projects/documents/index';
import projectRoutes from '@/routes/projects/index';
import taskEmailRoutes from '@/routes/projects/task-emails';

// UI Components
import DocumentDetailSheet from '@/components/projects/DocumentDetailSheet.vue';
import KanbanBoard from '@/components/projects/KanbanBoard.vue';
import ProjectCalendar from '@/components/projects/ProjectCalendar.vue';
import ProjectSwitcher from '@/components/projects/ProjectSwitcher.vue';
import TaskChainList from '@/components/projects/TaskChainList.vue';
import TaskReport from '@/components/reports/TaskReport.vue';
import ReprocessPromptModal from '@/components/ReprocessPromptModal.vue';

const props = defineProps<{
    projects: Project[];
    currentProject: (Project & { logo_url?: string | null }) | null;
    kanbanData: Record<string, ProjectDocument[]>;
    calendarItems?: CalendarItem[];
    activeTab: string;
    clients: Client[];
    documentTypeCatalog: DocumentSchemaItem[];
    canManageTranscripts: boolean;
    canManageProject: boolean;
    readDocumentIds: (string | number)[];
    meetingProvider: string | null;
    googlePickerConfigured: boolean;
    googleApiKey: string | null;
    googleAppId: string | null;
    recordingsData?: {
        recordings: Recording[];
        importedIds: string[];
        crossProjectImportedIds: string[];
        providerError: string | null;
        canManage: boolean;
    };
}>();

useEchoWatchdog(() => props.currentProject?.id);

// --- 1. KANBAN BASE LOGIC ---
const {
    selectedDocument,
    isSheetOpen,
    isCreateSheetOpen,
    createSheetProjectId,
    openCreateSheet,
    handleCreateNew,
    getTasksByRowAndStatus,
    getTaskCountByRowAndStatus,
    matchesFilters,
    updateAttribute,
    updateTags,
    refreshComments,
    onDragChange,
    openDetail,
    searchQuery,
    selectedPriorities,
    sortBy,
    availableTags,
    selectedTagIds,
    projectsById,
    assigneeOptionsByProjectId,
    applyLocalUpdate,
    removeLocalDocuments,
    localKanbanData,
} = useKanbanBoard(props);

// --- 2. AI PROCESSING (OBSERVER MODE) ---
const aiStatusMessageRef = ref('');
const activeTab = ref(props.activeTab);

// Each tab's "New Document" defaults the create form to whatever type someone creating from
// that tab almost always wants: Task from Tasks, Event from Campaign Calendar, Meeting Notes
// from Documentation (its rows are effectively all Meeting Notes once processed transcripts
// are hidden from the top level — see useDocumentTree.ts), Transcription from Recordings,
// since that's the tab for bringing in new raw source material. No default (the create form's
// own type picker) for any other tab.
const defaultTypeForCreate = computed<string | null>(() => {
    // Reports mirrors Tasks — it's the same underlying task data, just viewed as a report.
    if (activeTab.value === 'tasks' || activeTab.value === 'reports')
        return 'task';
    if (activeTab.value === 'calendar') return 'event';
    if (activeTab.value === 'hierarchy') return ACTION_ITEMS_KEY;
    if (activeTab.value === 'recordings') return INTAKE_KEY;
    return null;
});

// Mirrors defaultTypeForCreate's per-tab defaults in the "New ___" button's own label.
const createButtonLabel = computed(() => {
    if (activeTab.value === 'tasks' || activeTab.value === 'reports')
        return 'New Task';
    if (activeTab.value === 'calendar') return 'New Event';
    return 'New Document';
});

// The URL only gains an explicit `?tab=` when the user clicks a tab button (see updateTab()
// below) — on first load it can be absent even though `activeTab` (server-resolved from the
// query param, then a cookie, then a 'tasks' default) is already showing a specific tab. Various
// "open document" flows capture `window.location.href` as a `from` param so a document's "back"
// button returns to the exact tab the user was on; without this normalization, that capture can
// silently omit `?tab=`, so returning from a document would fall back to a stale cached tab
// instead of the one actually being viewed.
onMounted(() => {
    const url = new URL(window.location.href);
    if (url.searchParams.get('tab') !== activeTab.value) {
        url.searchParams.set('tab', activeTab.value);
        window.history.replaceState({}, '', url);
    }
});
const workflowRows = computed(() => {
    const columns = props.currentProject?.kanban_columns ?? [];

    return Object.keys(props.kanbanData).map((projectId) => {
        return { key: projectId, label: '', is_task: true, columns };
    });
});
const currentProjectDocumentSchema = computed(() =>
    props.documentTypeCatalog.filter((s) => s.is_task),
);

const { setDocToProcessing, setDocToTransitioning } = useDocumentActions(
    {
        project: props.currentProject as Project,
        documentSchema: currentProjectDocumentSchema.value,
    },
    aiStatusMessageRef,
    applyLocalUpdate,
);

const targetBeingCreated = ref<string | null>(null);
const isGenerating = ref(false);

// Object.values(localKanbanData.value).flat() alone (the old implementation) only ever
// contains task-type documents — Project::getKanbanDocuments() filters to is_task types before
// this ever reaches the client — so useAiProcessing()'s isAiProcessing below could never detect
// a still-processing Transcription/Meeting-Notes document (created via "New Document" -> the
// intake type, or any other non-task type): its "AI Sync Active" banner never appeared, and
// since isAiProcessing never went true, the reconciler poll fallback never started either, so a
// missed broadcast for that document had no self-healing path at all, only a manual refresh.
// Blending in every other currentProject.documents (own id not already present from Kanban, so
// the optimistically-updated Kanban copy always wins for a task) fixes both: detection now
// covers every document type, not just tasks.
const allDocs = computed(() => {
    const fromKanban = Object.values(
        localKanbanData.value,
    ).flat() as ProjectDocument[];
    const kanbanIds = new Set(fromKanban.map((d) => String(d.id)));
    const fromProjectDocs = (props.currentProject?.documents ?? []).filter(
        (d: ProjectDocument) => !kanbanIds.has(String(d.id)),
    );
    return [...fromKanban, ...fromProjectDocs];
});

const projectIdForEcho = computed(
    () => props.currentProject?.id?.toString() ?? null,
);

const { aiStatusMessage, aiProgress, isAiProcessing } = useAiProcessing(
    projectIdForEcho.value ?? 'NO_PROJECT',
    allDocs,
    targetBeingCreated,
    (incomingDoc: any) => {
        applyLocalUpdate(incomingDoc.id, incomingDoc);
    },
    () => {
        toast.success('Project Synced', {
            description: 'AI processing task completed.',
        });
    },
    (errorMessage) => {
        toast.error('AI Sync Error', { description: errorMessage });
    },
    removeLocalDocuments,
    ['currentProject', 'kanbanData'],
);

const { isImporting, importProgress, importMessage, startImporting } =
    useTaskListImportProgress();

const { setBanner, clearBanner } = useGlobalProcessingBanner();

watch(
    [isAiProcessing, aiProgress, aiStatusMessage],
    ([processing, progress, message]) => {
        if (processing) {
            setBanner('ai-processing', {
                title: 'AI Sync Active',
                message,
                progress,
                priority: BANNER_PRIORITY.AI_PROCESSING,
            });
        } else {
            clearBanner('ai-processing');
        }
    },
    { immediate: true },
);

watch(
    [isImporting, importProgress, importMessage],
    ([importing, progress, message]) => {
        if (importing) {
            setBanner('task-list-import', {
                title: 'Import Active',
                message,
                progress,
                priority: BANNER_PRIORITY.TASK_LIST_IMPORT,
            });
        } else {
            clearBanner('task-list-import');
        }
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    clearBanner('ai-processing');
    clearBanner('task-list-import');
});

// --- 3. UI METHODS & BREADCRUMBS ---
onKeyStroke('Escape', () => {
    searchQuery.value = '';
});

watch(aiStatusMessage, (val) => (aiStatusMessageRef.value = val));

const breadcrumbs = computed(() => [
    { title: 'Projects', href: '/projects' },
    { title: props.currentProject?.name ?? 'Select Project', href: '' },
]);

// Whether there's a project row to render — not whether any task within it currently
// matches the search/priority filter. Columns should stay visible (and editable) even when
// empty, rather than the whole board disappearing behind a "no results" state.
const hasRows = computed(() => workflowRows.value.length > 0);

const { reprocessableTypes } = useWorkflow();

const aiProcessedParentIds = computed(() => {
    const ids = new Set<string>();
    (props.currentProject?.documents ?? []).forEach((d: ProjectDocument) => {
        if (d.parent_id) ids.add(d.parent_id);
    });
    return ids;
});

// Async-imported transcripts (browser capture, mobile, provider-imported meeting) the current
// user hasn't opened yet — drives the Documentation tab dot and each row's own dot in
// TraceabilityRow.vue. A manual Google Doc/file import never lands here (see
// isAsyncImportedDocument) since the user who just did that already knows about it.
//
// A document with a child is skipped entirely, same as useDocumentTree.ts hiding it from the
// Documentation tab's own list once something's been generated from it — the child (which now
// carries the same recording_source/recording_id metadata, see DocumentImportFinalizer) is what
// the user is actually shown, so it's the one tracked instead. This also sidesteps an intake
// document's own processed_at being meaningless as a "done" signal (stamped up front to suppress
// its creation-time AI dispatch, see RecordingIntakeService) — only the child's processed_at,
// left genuinely null until ProcessDocumentAI fills it in, is checked below. Without this, the
// dot would light up the instant an import starts rather than once it's actually ready to look
// at.
const unreadDocumentIds = computed(() => {
    const readIds = new Set(props.readDocumentIds.map(String));
    const docs = props.currentProject?.documents ?? [];

    const parentIdsWithChildren = new Set<string>();
    docs.forEach((d: ProjectDocument) => {
        if (d.parent_id != null) parentIdsWithChildren.add(String(d.parent_id));
    });

    const ids = new Set<string>();
    docs.forEach((d: ProjectDocument) => {
        if (parentIdsWithChildren.has(String(d.id))) return;
        if (
            isAsyncImportedDocument(d) &&
            d.processed_at != null &&
            !readIds.has(String(d.id))
        ) {
            ids.add(String(d.id));
        }
    });
    return ids;
});

const onImportQueued = () => {
    targetBeingCreated.value = 'transcript';
    aiProgress.value = 5;
    activeTab.value = 'hierarchy';
    setPersistentCookie('last_active_tab', 'hierarchy');
};

const reprocessConfirmDoc = ref<UIProjectDocument | null>(null);

const handleReprocess = (id: string | number) => {
    const stringId = id.toString();
    const doc = allDocs.value.find((d) => d.id.toString() === stringId) as
        UIProjectDocument | undefined;

    if (!doc) return;

    isSheetOpen.value = false;

    // Nothing would be overwritten yet, so there's nothing to confirm.
    if (!aiProcessedParentIds.value.has(stringId)) {
        aiProgress.value = 5;
        void setDocToProcessing(doc);
        return;
    }

    reprocessConfirmDoc.value = doc;
};

const executeReprocess = (oneOffInstructions: string | null = null) => {
    const doc = reprocessConfirmDoc.value;
    reprocessConfirmDoc.value = null;
    if (!doc) return;

    aiProgress.value = 5;
    void setDocToProcessing(doc, oneOffInstructions);
};

const handleTransition = (
    id: string | number,
    payload: {
        toKey?: string;
        aiTemplateId: number;
        singleOutput?: boolean;
    },
) => {
    const stringId = id.toString();
    const doc = allDocs.value.find((d) => d.id.toString() === stringId) as
        UIProjectDocument | undefined;

    if (!doc) return;

    aiProgress.value = 5;
    void setDocToTransitioning(doc, payload);
    isSheetOpen.value = false;
};

// recordingsData is an optional prop backed by a live call to the meeting provider's API
// (see ProjectController::show()): it is never sent with a page load, only when asked for.
// updateTab() below includes it when landing on Recordings, refreshRecordings() fetches it
// on demand (bypassing the server's cache), and opening the page already on the Recordings
// tab (a ?tab=recordings link, or the remembered tab after switching projects) fetches it on
// mount. isRefreshingRecordings drives the "Checking…" state for all three, and clears once
// recordingsData arrives.
const isRefreshingRecordings = ref(
    activeTab.value === 'recordings' && props.recordingsData === undefined,
);

watch(
    () => props.recordingsData,
    (data) => {
        if (data !== undefined) isRefreshingRecordings.value = false;
    },
);

onMounted(() => {
    if (
        activeTab.value === 'recordings' &&
        props.recordingsData === undefined
    ) {
        loadRecordings(false);
    }
});

const switchProject = (projectId: number | string) => {
    router.get('/projects/' + projectId);
};

// Switching tabs is client-side only: every tab is drawn from data the page already has, so
// re-fetching the whole project (switcher list, every document, the board) just to show another
// tab cost a full server round trip each time. The URL's ?tab= and the last_active_tab cookie
// are updated so a refresh or the next project visit opens the same tab. calendarItems arrives
// as a deferred prop with the page (and is reloaded after edits that re-date tasks), and
// recordingsData is fetched only the first time Recordings is opened — after that, "Check for
// new recordings" or a page reload refreshes it.
const updateTab = (tab: string) => {
    activeTab.value = tab;
    setPersistentCookie('last_active_tab', tab);

    const url = new URL(window.location.href);
    url.searchParams.set('tab', tab);
    url.searchParams.delete('project');

    router.replace({
        url: url.pathname + url.search,
        props: (currentProps) => ({ ...currentProps, activeTab: tab }),
        preserveState: true,
        preserveScroll: true,
    });

    if (
        tab === 'recordings' &&
        props.recordingsData === undefined &&
        !isRefreshingRecordings.value
    ) {
        loadRecordings(false);
    }
};

// --- TASKS TAB: BOARD / LIST ---
// List mode (task chains) only exists for orgs that track task start dates — everyone else
// just gets the board, with no switch shown. The chosen mode is remembered per browser.
const page = usePage();
const usesTaskStartDates = computed(
    () => (page.props as any).orgMembership?.uses_task_start_dates ?? false,
);
const TASK_VIEW_STORAGE_KEY = 'projector:task-view';
const readTaskView = (): 'board' | 'list' => {
    try {
        return localStorage.getItem(TASK_VIEW_STORAGE_KEY) === 'list'
            ? 'list'
            : 'board';
    } catch {
        return 'board';
    }
};
const taskViewMode = ref<'board' | 'list'>(readTaskView());
watch(taskViewMode, (mode) => {
    try {
        localStorage.setItem(TASK_VIEW_STORAGE_KEY, mode);
    } catch {
        // Private mode / blocked storage — the choice just isn't remembered.
    }
});
const projectTasks = computed(
    () => localKanbanData.value[props.currentProject?.id ?? ''] ?? [],
);

// --- CALENDAR ITEM SHEET ---
// Calendar items are a flattened summary that also covers events and sub-project documents,
// none of which the board's own sheet state (useKanbanBoard) holds — so a clicked item's full
// record is fetched and shown in its own sheet instance here, the same way TaskReport.vue
// drives one for its rows.
const calendarDocument = ref<ProjectDocument | null>(null);
const isCalendarSheetOpen = ref(false);
const calendarItemsChanged = ref(false);

const openCalendarItem = async (item: CalendarItem) => {
    try {
        const { data } = await axios.get<ProjectDocument>(
            projectDocumentsRoutes.record.url({
                project: item.project_id,
                document: String(item.id),
            }),
        );
        calendarDocument.value = data;
        isCalendarSheetOpen.value = true;
    } catch {
        toast.error('Could not open this item.');
    }
};

const isOnBoard = (documentId: string | number) =>
    Object.values(localKanbanData.value)
        .flat()
        .some((doc) => String(doc.id) === String(documentId));

const saveCalendarDocument = async (fields: Record<string, unknown>) => {
    const doc = calendarDocument.value!;
    const saved = await saveDocument(String(doc.project_id), doc.id, fields, {
        current: doc,
        apply: (values) => {
            if (calendarDocument.value?.id === doc.id) {
                Object.assign(calendarDocument.value, values);
            }
            // Keeps the Tasks tab in step when the item is one of its cards — never adds an
            // event (or a sub-project task) to the board, which applyLocalUpdate would do for
            // an id it doesn't already hold.
            if (isOnBoard(doc.id)) {
                applyLocalUpdate(doc.id, values);
            }
        },
    });
    if (saved) {
        calendarItemsChanged.value = true;
    }
    return saved;
};

// Dates, name and tags all show on the calendar, so it's refreshed once the sheet closes
// rather than after every keystroke-level save.
watch(isCalendarSheetOpen, (open) => {
    if (!open && calendarItemsChanged.value) {
        calendarItemsChanged.value = false;
        router.reload({ only: ['calendarItems'] });
    }
});

// A save that re-dated tasks down a chain changes the calendar's bars too.
const reloadCalendarItems = useDebounceFn(
    () => router.reload({ only: ['calendarItems'] }),
    300,
);
useEventListener(window, DOCUMENTS_SAVED_EVENT, (event: Event) => {
    if ((event as CustomEvent<DocumentsSavedDetail>).detail.cascaded) {
        void reloadCalendarItems();
    }
});

const refreshCalendarDocumentComments = async (documentId: string | number) => {
    const doc = calendarDocument.value;
    if (!doc || String(doc.id) !== String(documentId)) return;

    const response = await axios.get('/comments', {
        params: { type: 'document', id: documentId },
    });
    doc.comments = response.data.comments;
};

const importTaskListOptionsRef = useTemplateRef('importTaskListOptionsRef');

// The Campaign Calendar's "Import Events" button lands here — opens the native file picker
// directly (ImportTaskListOptions is mounted via v-show, not v-if, regardless of which tab is
// active, so its ref is valid immediately) with the confirm modal pre-set to "Event List",
// without switching tabs — the Dialog renders via its own teleport, and the confirm/store flow
// already redirects to the Campaign Calendar on completion (see ImportTaskList::finish()), so
// there's nothing here that actually needs the Import tab itself to be showing.
const openEventImport = () => {
    importTaskListOptionsRef.value?.openEventImport();
};

// The Tasks tab's "Import Tasks" button — same mechanism as openEventImport() above, pre-set
// to "Task List" instead.
const openTaskImport = () => {
    importTaskListOptionsRef.value?.openTaskImport();
};

// "Import Data" (Tasks and Calendar tabs) — same mechanism, but opens ImportTransformationModal
// instead of the single-type confirm modal, since one sheet's rows can become any mix of Tasks
// and Events rather than a single fixed type.
const openSmartImport = () => {
    importTaskListOptionsRef.value?.openSmartImport();
};

const tabActionsTarget = useTemplateRef('tabActionsTarget');

const importDocumentOptionsRef = useTemplateRef('importDocumentOptionsRef');

// The Documentation tab's "Import Document" button opens ImportDocumentOptions' modal, which
// holds the Google Docs / Word / Text options that used to live inline on the Import tab.
const openDocumentImport = () => {
    importDocumentOptionsRef.value?.openImportModal();
};

// fresh skips the server's cached copy of the provider's list (the "Check for New
// Recordings" button); opening the page on the Recordings tab is happy with the cached one.
const loadRecordings = (fresh: boolean) => {
    isRefreshingRecordings.value = true;
    router.reload({
        only: ['recordingsData'],
        headers: fresh ? { 'X-Refresh-Recordings': '1' } : {},
        onFinish: () => {
            isRefreshingRecordings.value = false;
        },
    });
};

const refreshRecordings = () => loadRecordings(true);

const generateDeliverables = () => {
    if (!props.currentProject) return;
    router.post(
        projectRoutes.generate.url(props.currentProject.id),
        {},
        {
            onBefore: () => {
                isGenerating.value = true;
            },
            onFinish: () => {
                isGenerating.value = false;
            },
        },
    );
};

// --- 4. DOCUMENT MANAGER ACTIONS ---
const confirmDelete = (doc: ProjectDocument) => {
    if (!props.currentProject) return;

    if (confirm(`Are you sure you want to delete ${doc.name}?`)) {
        router.delete(
            projectDocumentsRoutes.destroy({
                project: props.currentProject.id,
                document: String(doc.id),
            }).url,
            {
                onSuccess: () => toast.success('Document deleted'),
                onError: () => toast.error('Failed to delete document'),
            },
        );
    }
};

const handleCreateNavigation = (projectId: string) => {
    // Tasks/Reports tabs open the create-mode sheet instead of navigating away — see
    // DocumentDetailSheet.vue's `mode: 'create'`. Every other tab (Calendar/Documentation/
    // Recordings) keeps the existing full-page form, since only task creation has a sheet
    // equivalent.
    if (defaultTypeForCreate.value === 'task') {
        openCreateSheet(projectId);
        return;
    }

    router.visit(projectDocumentsRoutes.create({ project: projectId }).url, {
        data: {
            redirect: window.location.href,
            ...(defaultTypeForCreate.value
                ? { type: defaultTypeForCreate.value }
                : {}),
        },
    });
};

const taskReportRef = useTemplateRef('taskReportRef');

// The Kanban board's own local state (localKanbanData) is unrelated to the Reports tab's own
// result list (see TaskReport.vue's own `results` ref) — patch both so the new task shows up
// immediately regardless of which of the two tabs was open when "New Task" was clicked.
const handleTaskCreated = (doc: ProjectDocument) => {
    applyLocalUpdate(doc.id, doc);
    if (activeTab.value === 'reports') {
        taskReportRef.value?.refreshAfterCreate();
    }
};

// Each email dropped on the board becomes a task. A single one opens right away, so the title,
// assignee and due date read from it can be checked.
const isCreatingFromEmail = ref(false);
const createTasksFromEmails = async (files: File[]) => {
    if (!props.currentProject || isCreatingFromEmail.value) return;

    const url = taskEmailRoutes.store.url({ project: props.currentProject.id });
    const created: ProjectDocument[] = [];
    isCreatingFromEmail.value = true;

    for (const file of files) {
        const toastId = toast.loading(`Creating a task from ${file.name}…`);
        const formData = new FormData();
        formData.append('file', file);
        try {
            const { data } = await axios.post<ProjectDocument>(url, formData);
            handleTaskCreated(data);
            created.push(data);
            toast.success('Task created from email', { id: toastId });
        } catch (error) {
            toast.error(emailUploadError(error), { id: toastId });
        }
    }

    isCreatingFromEmail.value = false;
    if (files.length === 1 && created.length === 1 && !isSheetOpen.value) {
        openDetail(created[0]);
    }
};

const { isDraggingEmail, chooseEmails, emailDropHandlers } = useEmailDrop(
    createTasksFromEmails,
    () => !!props.currentProject && !props.currentProject.inactive,
);

const isReactivateModalOpen = ref(false);
const isReactivating = ref(false);

const reactivateProject = () => {
    if (!props.currentProject) return;
    isReactivating.value = true;
    router.patch(
        projectRoutes.reactivate.url(String(props.currentProject.id)),
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                isReactivateModalOpen.value = false;
                toast.success('Project reactivated');
            },
            onFinish: () => {
                isReactivating.value = false;
            },
        },
    );
};

watch(
    () => props.currentProject,
    (newProject) => {
        if (newProject?.id) {
            localStorage.setItem('last_project_id', newProject.id.toString());
        }
    },
    { immediate: true },
);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <div
            v-if="!currentProject"
            class="flex min-h-[60vh] flex-col items-center justify-center p-6"
        >
            <div class="mb-4 rounded-full bg-gray-100 p-4">
                <ShieldAlert class="h-12 w-12 text-gray-400" />
            </div>
            <h2 class="text-xl font-bold text-gray-900">No Projects Found</h2>
            <p class="max-w-xs text-center text-gray-500">
                You haven't been assigned to any projects yet. Please contact
                your administrator.
            </p>
        </div>

        <div v-else class="w-full space-y-8 p-6">
            <div
                class="flex w-full flex-col items-start justify-between gap-4 sm:flex-row sm:items-center"
            >
                <div class="flex w-full items-center gap-3 sm:w-auto">
                    <ProjectSwitcher
                        :projects="projects"
                        :current-project="currentProject"
                        :clients="clients"
                        @switch="switchProject"
                    />
                </div>

                <div class="flex w-full items-center gap-2 sm:w-auto">
                    <!-- Each tab teleports its own action button(s) here (see the
                         tabActionsTarget Teleports below) instead of this header knowing every
                         tab's buttons via a growing list of v-ifs. `display: contents` so the
                         teleported buttons lay out as direct flex items of this row, not as
                         children of this otherwise-empty wrapper. Bound by ref rather than a
                         "#tab-actions-target" CSS selector, and each Teleport is gated on
                         tabActionsTarget being set, because a selector (or an unguarded ref) can
                         resolve before this div is actually attached to the document on first
                         mount — Vue requires the target to already exist for a Teleport to find
                         it, and this div is rendered by the very same mount pass as the Teleports
                         targeting it, so without the guard the browser logs "Failed to locate
                         Teleport target" and the button silently never appears. -->
                    <div ref="tabActionsTarget" class="contents"></div>
                    <Button
                        v-if="!currentProject.inactive"
                        @click="handleCreateNavigation(currentProject.id)"
                        class="h-11 rounded-xl bg-projector-primary-600 px-6 font-bold whitespace-nowrap text-white hover:bg-projector-primary-700"
                    >
                        <PlusIcon class="mr-2 h-4 w-4" />
                        {{ createButtonLabel }}
                    </Button>
                    <Button
                        v-else
                        @click="isReactivateModalOpen = true"
                        class="h-11 rounded-xl bg-emerald-600 px-6 font-bold whitespace-nowrap text-white hover:bg-emerald-700"
                    >
                        <RefreshCw class="mr-2 h-4 w-4" /> Reactivate Project
                    </Button>
                </div>

                <Dialog
                    :open="isReactivateModalOpen"
                    @update:open="isReactivateModalOpen = false"
                >
                    <DialogContent class="sm:max-w-[425px]">
                        <DialogHeader>
                            <DialogTitle>Reactivate Project</DialogTitle>
                            <DialogDescription>
                                Are you sure you would like to reactivate this
                                project?
                            </DialogDescription>
                        </DialogHeader>
                        <DialogFooter class="gap-2 sm:gap-4">
                            <Button
                                variant="outline"
                                @click="isReactivateModalOpen = false"
                                :disabled="isReactivating"
                            >
                                Cancel
                            </Button>
                            <Button
                                @click="reactivateProject"
                                :disabled="isReactivating"
                                class="bg-emerald-600 text-white hover:bg-emerald-700"
                            >
                                <RefreshCw
                                    v-if="isReactivating"
                                    class="mr-2 h-4 w-4 animate-spin"
                                />
                                Reactivate
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </div>

            <div
                class="mb-6 flex items-center border-b border-gray-200 dark:border-gray-700"
            >
                <button
                    v-for="tab in [
                        'tasks',
                        'reports',
                        'calendar',
                        'hierarchy',
                        'recordings',
                    ]"
                    :key="tab"
                    @click="updateTab(tab)"
                    :class="[
                        '-mb-[1px] flex items-center gap-1.5 border-b-2 px-8 py-4 text-[10px] font-black tracking-[0.2em] uppercase transition-all',
                        activeTab === tab
                            ? 'border-projector-primary-500 text-projector-primary-600'
                            : 'border-transparent text-gray-400 hover:text-gray-600',
                    ]"
                >
                    {{
                        tab === 'hierarchy'
                            ? 'Documentation'
                            : tab === 'recordings'
                              ? 'Transcripts'
                              : tab === 'calendar'
                                ? 'Calendar'
                                : tab === 'reports'
                                  ? 'Reports'
                                  : 'Tasks'
                    }}
                    <span
                        v-if="tab === 'hierarchy' && unreadDocumentIds.size > 0"
                        class="h-1.5 w-1.5 shrink-0 rounded-full bg-projector-primary-500"
                    />
                </button>
            </div>

            <div
                v-show="activeTab === 'tasks'"
                class="relative"
                v-on="emailDropHandlers"
            >
                <div
                    v-if="isDraggingEmail"
                    class="pointer-events-none absolute inset-0 z-20 flex items-start justify-center rounded-2xl border-2 border-dashed border-projector-primary-500 bg-projector-primary-50/80 pt-24 text-sm font-bold text-projector-primary-600 dark:bg-projector-primary-950/80 dark:text-projector-primary-400"
                >
                    <span class="flex items-center gap-2">
                        <Mail class="h-5 w-5" />
                        Drop the email to create a task
                    </span>
                </div>
                <!-- Reports shows this same button (see the Reports tab further down) since
                     it's the same underlying task data, just viewed as a report — the Teleport
                     itself lives here regardless of which of the two tabs is active. -->
                <Teleport
                    v-if="tabActionsTarget"
                    :to="tabActionsTarget"
                    :disabled="activeTab !== 'tasks' && activeTab !== 'reports'"
                >
                    <Button
                        v-if="!currentProject.inactive"
                        variant="outline"
                        :disabled="isCreatingFromEmail"
                        @click="chooseEmails"
                        class="h-11 rounded-xl px-6 font-bold whitespace-nowrap"
                    >
                        <Mail class="mr-2 h-4 w-4" />
                        Import Email
                    </Button>
                    <Button
                        v-if="!currentProject.inactive && canManageTranscripts"
                        variant="outline"
                        @click="openTaskImport"
                        class="h-11 rounded-xl px-6 font-bold whitespace-nowrap"
                    >
                        <Upload class="mr-2 h-4 w-4" />
                        Import Tasks
                    </Button>
                    <Button
                        v-if="!currentProject.inactive && canManageTranscripts"
                        variant="outline"
                        @click="openSmartImport"
                        class="h-11 rounded-xl px-6 font-bold whitespace-nowrap"
                    >
                        <Upload class="mr-2 h-4 w-4" />
                        Import Data
                    </Button>
                </Teleport>
                <KanbanBoard
                    v-model:searchQuery="searchQuery"
                    v-model:selectedPriorities="selectedPriorities"
                    v-model:sortBy="sortBy"
                    v-model:selectedTagIds="selectedTagIds"
                    :available-tags="availableTags"
                    :projects-by-id="projectsById"
                    :assignee-options-by-project-id="assigneeOptionsByProjectId"
                    :current-project="currentProject"
                    :has-rows="hasRows"
                    :workflow-rows="workflowRows"
                    :get-tasks-by-row-and-status="getTasksByRowAndStatus"
                    :get-task-count-by-row-and-status="
                        getTaskCountByRowAndStatus
                    "
                    :matches-filters="matchesFilters"
                    :on-drag-change="onDragChange"
                    :open-detail="openDetail"
                    :handle-create-new="handleCreateNew"
                    :update-attribute="
                        (docId, field, val) =>
                            updateAttribute(
                                docId,
                                { [field]: val },
                                'Changes saved',
                            )
                    "
                    :update-tags="
                        (docId, categories) => updateTags(docId, categories)
                    "
                    :can-manage-columns="canManageProject"
                    :show-view-toggle="usesTaskStartDates"
                    v-model:view-mode="taskViewMode"
                >
                    <template #list>
                        <TaskChainList
                            :tasks="projectTasks"
                            :matches-filters="matchesFilters"
                            :columns="currentProject.kanban_columns ?? []"
                            :assignee-options="
                                assigneeOptionsByProjectId.get(
                                    currentProject.id,
                                ) ?? []
                            "
                            @open="openDetail"
                            @update="
                                (docId, field, value, message) =>
                                    updateAttribute(
                                        docId,
                                        { [field]: value },
                                        message ?? 'Changes saved',
                                    )
                            "
                        />
                    </template>
                </KanbanBoard>
            </div>

            <div v-show="activeTab === 'calendar'">
                <Teleport
                    v-if="tabActionsTarget"
                    :to="tabActionsTarget"
                    :disabled="activeTab !== 'calendar'"
                >
                    <Button
                        v-if="!currentProject.inactive && canManageTranscripts"
                        variant="outline"
                        @click="openEventImport"
                        class="h-11 rounded-xl px-6 font-bold whitespace-nowrap"
                    >
                        <Upload class="mr-2 h-4 w-4" />
                        Import Events
                    </Button>
                    <Button
                        v-if="!currentProject.inactive && canManageTranscripts"
                        variant="outline"
                        @click="openSmartImport"
                        class="h-11 rounded-xl px-6 font-bold whitespace-nowrap"
                    >
                        <Upload class="mr-2 h-4 w-4" />
                        Import Data
                    </Button>
                </Teleport>
                <Deferred data="calendarItems">
                    <template #fallback>
                        <div class="grid animate-pulse grid-cols-7 gap-1">
                            <div
                                v-for="i in 35"
                                :key="i"
                                class="h-24 rounded-md bg-gray-100 dark:bg-gray-800"
                            />
                        </div>
                    </template>

                    <ProjectCalendar
                        :project-id="currentProject.id"
                        :items="calendarItems!"
                        :can-manage-imports="canManageTranscripts"
                        @import-events="openEventImport"
                        @open-item="openCalendarItem"
                    />
                </Deferred>
            </div>

            <div v-show="activeTab === 'hierarchy'">
                <Teleport
                    v-if="tabActionsTarget"
                    :to="tabActionsTarget"
                    :disabled="activeTab !== 'hierarchy'"
                >
                    <Button
                        v-if="!currentProject.inactive && canManageTranscripts"
                        variant="outline"
                        @click="openDocumentImport"
                        class="h-11 rounded-xl px-6 font-bold whitespace-nowrap"
                    >
                        <Upload class="mr-2 h-4 w-4" />
                        Import Document
                    </Button>
                </Teleport>
                <ImportDocumentOptions
                    ref="importDocumentOptionsRef"
                    :project-id="currentProject!.id"
                    :can-manage="canManageTranscripts"
                    :google-picker-configured="googlePickerConfigured"
                    :google-api-key="googleApiKey"
                    :google-app-id="googleAppId"
                    :documents="currentProject.documents"
                    :document-type-catalog="documentTypeCatalog"
                    :meeting-provider="meetingProvider"
                />
                <DocumentManager
                    :project="currentProject"
                    :live-documents="currentProject.documents"
                    :document-type-catalog="documentTypeCatalog"
                    :is-generating="isGenerating"
                    :unread-document-ids="unreadDocumentIds"
                    @confirm-delete="confirmDelete"
                    @generate="generateDeliverables"
                />
            </div>

            <div v-show="activeTab === 'recordings'">
                <!-- Live capture straight from the browser — no meeting provider needed, works
                     for any call the user has open in a tab (or, on Windows, anywhere on
                     screen), so it's shown regardless of whether one is configured below. -->
                <div class="mb-6">
                    <BrowserAudioCapture
                        :project-id="currentProject.id"
                        :can-manage="canManageTranscripts"
                    />
                </div>

                <div class="mb-4">
                    <div
                        v-if="!meetingProvider"
                        class="flex flex-col items-center justify-center rounded-2xl border border-dashed border-gray-200 py-16 dark:border-gray-700"
                    >
                        <p class="text-sm font-bold text-gray-500">
                            No meeting provider configured
                        </p>
                        <p class="mt-1 text-xs text-gray-400">
                            Configure a provider in Organization Settings to
                            import recordings.
                        </p>
                    </div>

                    <template v-else>
                        <div class="mb-4 flex items-center justify-end gap-2">
                            <RefreshCw
                                v-if="isRefreshingRecordings"
                                class="h-3.5 w-3.5 animate-spin text-gray-400"
                            />
                            <button
                                type="button"
                                :disabled="isRefreshingRecordings"
                                class="text-[10px] font-black tracking-[0.2em] text-gray-400 uppercase transition-colors hover:text-gray-600 disabled:cursor-not-allowed disabled:opacity-50 dark:hover:text-gray-300"
                                @click="refreshRecordings"
                            >
                                {{
                                    isRefreshingRecordings
                                        ? 'Checking…'
                                        : 'Check for New Recordings'
                                }}
                            </button>
                        </div>

                        <Deferred data="recordingsData">
                            <template #fallback>
                                <div class="grid gap-0.5">
                                    <div
                                        v-for="i in 4"
                                        :key="i"
                                        class="flex h-12 animate-pulse items-center gap-3 px-2"
                                    >
                                        <div
                                            class="h-3.5 w-3.5 shrink-0 rounded bg-gray-100 dark:bg-gray-800"
                                        />
                                        <div
                                            class="flex flex-1 items-center gap-3"
                                        >
                                            <div
                                                class="h-3 w-40 rounded bg-gray-100 dark:bg-gray-800"
                                            />
                                            <div
                                                class="h-2.5 w-24 rounded bg-gray-100 dark:bg-gray-800"
                                            />
                                        </div>
                                        <div
                                            class="h-8 w-20 rounded-md bg-gray-100 dark:bg-gray-800"
                                        />
                                    </div>
                                </div>
                            </template>

                            <AvailableRecordings
                                :project-id="currentProject.id"
                                :recordings="recordingsData!.recordings"
                                :imported-ids="recordingsData!.importedIds"
                                :cross-project-imported-ids="
                                    recordingsData!.crossProjectImportedIds
                                "
                                :can-manage="recordingsData!.canManage"
                                :provider-error="recordingsData!.providerError"
                                @import-queued="onImportQueued"
                                @import-failed="targetBeingCreated = null"
                            />
                        </Deferred>
                    </template>
                </div>

                <ImportTaskListOptions
                    ref="importTaskListOptionsRef"
                    :project-id="currentProject!.id"
                    :can-manage="canManageTranscripts"
                    :document-type-catalog="documentTypeCatalog"
                    @started="startImporting"
                />
            </div>

            <div v-show="activeTab === 'reports'">
                <TaskReport ref="taskReportRef" :project="currentProject" />
            </div>
        </div>

        <DocumentDetailSheet
            v-if="selectedDocument"
            :reprocessable-types="reprocessableTypes"
            :ai-processed-parent-ids="aiProcessedParentIds"
            v-model:open="isSheetOpen"
            :document="selectedDocument as ProjectDocument"
            @handle-reprocess="handleReprocess"
            @handle-transition="handleTransition"
            :save="
                (fields) =>
                    updateAttribute(
                        selectedDocument!.id,
                        fields,
                        'Changes saved',
                    )
            "
            @comments-changed="(id) => refreshComments(id)"
        />

        <DocumentDetailSheet
            v-else-if="isCreateSheetOpen"
            mode="create"
            :project-id="createSheetProjectId ?? undefined"
            :reprocessable-types="reprocessableTypes"
            :ai-processed-parent-ids="aiProcessedParentIds"
            v-model:open="isCreateSheetOpen"
            @created="handleTaskCreated"
        />

        <DocumentDetailSheet
            v-if="calendarDocument"
            v-model:open="isCalendarSheetOpen"
            :document="calendarDocument"
            :reprocessable-types="reprocessableTypes"
            :ai-processed-parent-ids="aiProcessedParentIds"
            :save="saveCalendarDocument"
            @handle-reprocess="handleReprocess"
            @handle-transition="handleTransition"
            @comments-changed="refreshCalendarDocumentComments"
        />

        <ReprocessPromptModal
            :open="!!reprocessConfirmDoc"
            title="Reprocess Document?"
            :description="reprocessDescription(reprocessConfirmDoc)"
            @close="reprocessConfirmDoc = null"
            @confirm="executeReprocess"
        />
    </AppLayout>
</template>
