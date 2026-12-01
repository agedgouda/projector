import { InertiaLinkProps } from '@inertiajs/vue3';
import type { LucideIcon } from '@lucide/vue';

declare global {
    // --- AUTH & USER ---
    export interface User {
        id: number;
        first_name: string;
        last_name: string;
        name: string;
        email: string;
        avatar?: string;
        email_verified_at: string | null;
        timezone?: string | null;
        roles: string[];
        clients: string[];
        permissions: string[];
        organizations?: Organization[];
        // These are populated when viewing the User Index
        row_key?: string;
        is_super?: boolean;
        organization_name?: string;
        organization_id?: string | null;
        has_password?: boolean;
    }

    export interface Auth {
        user: User;
        active_org_id: string | null;
        impersonating?: { id: number; name: string } | null;
        [key: string]: any;
    }

    // --- CORE MODELS ---
    export interface Client {
        id: string; // UUID
        organization_id: string;
        company_name: string;
        contact_name: string;
        contact_phone: string | null;
        email: string | null;
        industry: string | null;
        inactive: boolean;
        logo_url?: string | null;
        users?: User[];
        organization: Organization;
        projects?: Project[];
        created_at: string;
        updated_at: string;
    }

    export interface DocumentSchemaItem {
        key: string;
        label: string;
        is_task: boolean;
        plural_label?: string;
    }

    export interface LifecycleStep {
        id?: number;
        lifecycle_template_id?: string;
        order: number;
        label: string;
        description?: string | null;
        color?: string | null;
    }

    export interface LifecycleTemplate {
        id: string; // UUID
        name: string;
        organization_id?: string | null;
        lifecycle_steps?: LifecycleStep[];
        created_at: string;
        updated_at: string;
    }

    export interface Project {
        id: string; // UUID
        name: string;
        description: string | null;
        description_quality: 'good' | 'vague' | null;
        client_id: string;
        lifecycle_template_id?: string | null;
        current_lifecycle_step_id?: number | null;
        logo_url?: string | null;
        inactive: boolean;
        parent_id?: string | null;

        // Relationships
        client: Client;
        lifecycle_template?: LifecycleTemplate | null;
        documents?: ProjectDocument[];
        tasks: Task[];
        current_lifecycle_step?: LifecycleStep | null;
        kanban_columns?: KanbanColumnDef[];
        // The project family's full category set (shared with subprojects) — see
        // Project::familyCategories()/withResolvedFamilyCategories() on the backend.
        categories?: CategoryDef[];
        children?: Project[];

        // Meta
        documents_count?: number;
        created_at: string;
        updated_at: string;
    }

    // --- TASKS, DISCUSSIONS & FLAT TYPES ---
    // A project's Kanban columns are user-defined per project (see KanbanColumn on the
    // backend), so this is just an opaque key into that project's own column list now,
    // not a fixed set of values.
    export type TaskStatus = string;
    export type TaskPriority = 'low' | 'medium' | 'high' | 'urgent';

    export interface KanbanColumnDef {
        id: number;
        key: string;
        label: string;
        color: string | null;
        order: number;
    }

    export interface CategoryDef {
        id: string;
        project_id: string;
        name: string;
        color: string;
    }

    // One pass turns some or all of an uploaded source into one record type (Task or Event) —
    // see ImportTransformationModal.vue. A spreadsheet-source pass carries `mapping` (column ->
    // field); a text-source pass carries `extraction_rule` (a plain-English rule) instead, since
    // there are no columns to map against a text source — see SpreadsheetClassificationService
    // vs TextExtractionService. Only one of the two is ever populated, per the modal's sourceMode.
    export interface ImportTransformationPass {
        list_type: 'task' | 'event';
        mapping?: Record<string, string | null>;
        extraction_rule?: string;
        rationale?: string | null;
    }

    export interface SavedImportTransformation {
        id: number;
        name: string;
        description: string | null;
        type: 'spreadsheet_import' | 'text_import';
        import_config: { passes: ImportTransformationPass[] } | null;
    }

    export interface DocumentMetadata {
        criteria: string[];
        raw_data?: {
            criteria?: string[];
            [key: string]: any;
        };
        error?: string;
        failed_at?: string;
        recording_id?: string | null;
        recording_source?:
            | 'mobile_recording'
            | 'browser_capture'
            | 'recording_upload'
            | 'provider_audio';
        [key: string]: any;
    }

    // A project another board this task's home project could move to, or be shown on
    // alongside — see Project::familyProjectIds()/DocumentController.php on the backend.
    export interface BoardOption {
        id: string;
        name: string;
    }

    export interface ProjectDocument {
        id: string | number; // UUID in DB, but sometimes number in UI state
        project_id: string;
        parent_id: string | null;
        name: string;
        type: string;
        content: string | null;
        status: 'todo' | 'in_progress' | 'done';
        creator_id: number | null;
        editor_id: number | null;
        assignee_id: number | null;
        pending_assignee_invitation_id: number | null;
        processing_triggered_by_user_id: number | null;
        task_status: TaskStatus;
        priority: TaskPriority;
        due_at: string | null;
        external_due_at: string | null;
        start_at: string | null;
        predecessor_id?: string | null;
        children_exists?: boolean;
        content_updated_at?: string | null;
        custom_prompt?: string | null;
        custom_prompt_mode?: 'add' | 'replace' | null;
        last_ai_template_id?: number | null;

        // Relationships
        creator?: User;
        editor?: User;
        assignee?: User;
        pending_assignee?: OrganizationInvitation;
        categories?: CategoryDef[];
        comments?: Comment[];
        project?: Partial<Project>;
        parent?: ProjectDocument | null;
        children?: ProjectDocument[];
        tasks?: Task[];
        last_ai_template?: { id: number; name: string } | null;

        embedding: any | null;
        metadata: DocumentMetadata;
        processed_at: string | null;
        created_at: string;
        updated_at: string;
    }

    export type UIProjectDocument = ProjectDocument & {
        processingError?: string | null;
        currentStatus?: string;
    };

    export interface CalendarItem {
        id: string;
        name: string;
        content: string | null;
        type: string;
        is_task: boolean;
        project_id: string;
        project_name: string;
        is_subproject: boolean;
        due_at: string | null;
        external_due_at: string | null;
        start_at: string | null;
        predecessor_id?: string | null;
        task_status: TaskStatus;
        // Events are capped to a single tag (see DocumentController::updateAttributes()); tasks can carry any number.
        categories: CategoryDef[];
    }

    export interface DocumentFields extends DocumentForm {
        id: string;
        project_id: string;
    }
    export interface ExtendedDocument extends ProjectDocument {
        currentStatus?: string | null; // Temporary AI status (e.g., "Analyzing...")
        hasError?: boolean; // UI flag for highlighting rows
        processingError?: string | null; // The specific error message from a failed AI Job
        children?: ExtendedDocument[]; // The recursive tree structure
        task_status: TaskStatus;
        priority: TaskPriority;
        due_at: string | null;
        user?: User;
        comments?: Comment[];
    }

    export interface DocumentForm {
        name: string;
        type: string;
        content: string | null;
        assignee_id: number | null;
        priority: TaskPriority;
        task_status: TaskStatus;
        due_at: string | null;
        start_at: string | null;
        predecessor_id?: string | null;
        external_due_at: string | null;
        metadata: DocumentMetadata;
        custom_prompt: string | null;
        custom_prompt_mode: 'add' | 'replace';
    }

    export interface Task {
        // Primary & Foreign Keys (UUIDs)
        id: number;
        project_id: string;
        assignee_id: number | null;
        document_id: string | null;

        // Task Content
        title: string;
        description: string | null;

        // Workflow State
        status: TaskStatus;
        priority: TaskPriority;

        // Dates
        due_at: string | null; // ISO string from Laravel backend
        created_at: string;
        updated_at: string;

        // Optional Eager-Loaded Relationships
        project: Project;
        document?: ProjectDocument;
        assignee?: User;
    }

    export interface TaskFromDoc {
        id: string; // document ID
        title: string;
        description: string;
        assignee_id: number | null;
        assignee?: User | null; // optional, may not exist
        due_at: string | null;
        priority: TaskPriority;
        status: TaskStatus;
        sourceType: string; // document type
    }

    export interface FlatTask {
        id?: number | string;
        project_id: string;
        document_id: string | null;
        title: string;
        description: string | null;
        status: any;
        priority: any;
        assignee_id: number | null;
        due_at: string | null;
        [key: string]: any;
    }

    export interface Comment {
        id: number;
        user_id: number;
        body: string;
        commentable_type: string;
        commentable_id: number | string;
        created_at: string;
        updated_at: string;
        deleted_at?: string | null;
        user?: User;
    }
    export interface AiDriverOption {
        value: string;
        label: string;
    }
    export interface TranscriptDeliverySummary {
        id: string;
        title: string | null;
        status: 'received' | 'imported' | 'failed';
        content_kind: 'transcript' | 'notes' | null;
        error: string | null;
        document_id: string | null;
        received_at: string | null;
    }
    export interface TranscriptSourceOption {
        value: string;
        label: string;
        api_key_help: string;
    }
    // Shown once, right after connecting a notetaker Projector can't register itself with.
    export interface TranscriptSetup {
        source_label: string;
        setup_url: string | null;
        steps: string[];
        url: string;
        secret: string;
    }
    export interface TranscriptConnectionSummary {
        id: string;
        source: string;
        source_label: string;
        content_preference: 'transcript' | 'notes' | 'both';
        last_received_at: string | null;
        project: { id: string; name: string };
        deliveries: TranscriptDeliverySummary[];
    }
    export interface Organization {
        id: string; // UUID
        name: string;
        logo?: string;
        website?: string;
        email?: string;
        created_at?: string;
        updated_at?: string;
        vector_driver?: string;
        llm_driver?: string;
        vector_config?: string;
        llm_config?: string;
        meeting_provider?: string;
        uses_external_due_dates?: boolean;
        uses_task_start_dates?: boolean;
        meeting_config_form?: {
            account_id: string;
            tenant_id: string;
            client_id: string;
            has_client_secret: boolean;
            service_account_email: string;
            impersonate_email: string;
            has_private_key: boolean;
            has_bot_token: boolean;
        };

        // Optional relations and permissions included globally
        users?: User[];
        invitations?: OrganizationInvitation[];
        can?: {
            update: boolean;
            manage_users: boolean;
            delete: boolean;
        };
    }

    export interface OrganizationInvitation {
        id: number;
        email: string;
        first_name?: string | null;
        last_name?: string | null;
        role: string;
        token: string;
        expires_at: string;
        email_status?: InvitationEmailStatus | null;
        email_status_at?: string | null;
        email_status_detail?: string | null;
    }

    /** Delivery status of an invitation's email, as reported by Resend (see EmailDeliveryStatus.php). */
    export type InvitationEmailStatus =
        | 'sent'
        | 'delivery_delayed'
        | 'delivered'
        | 'opened'
        | 'bounced'
        | 'failed'
        | 'suppressed'
        | 'complained';

    // --- STATUS MEETINGS ---
    export interface StatusMeetingLinkedDocument {
        id: string;
        name: string;
        type: string;
        project_id: string;
        project_name: string;
        client_name: string;
    }

    export interface StatusMeetingDraftGroup {
        group_id: string;
        project_id: string | null;
        project_name: string;
        client_name: string;
        document_title: string;
    }

    export interface StatusMeeting {
        id: string;
        name: string;
        type: string;
        content: string;
        processed_at: string | null;
        created_at: string;
        creator?: { id: number; name: string } | null;
        processing_triggered_by_user_id: number | null;
        ai_draft_status:
            'processing' | 'pending_review' | 'committed' | 'failed' | null;
        ai_draft_error?: string | null;
        ai_draft_groups: StatusMeetingDraftGroup[];
        linked_documents: StatusMeetingLinkedDocument[];
    }

    export interface RecordingsData {
        recordings: Recording[];
        importedIds: string[];
        providerError: string | null;
    }

    // --- MEETING TRANSCRIPTS ---
    export interface Recording {
        id: string;
        title: string;
        started_at: string;
        duration_minutes: number;
        // false for a recording with no provider transcript, which Projector transcribes from
        // its audio on import (see App\Contracts\ProvidesRecordingAudio); absent means true.
        has_transcript?: boolean;
    }

    // One button per recording row in RecordingsList.vue — lets each context (project vs.
    // organization) supply its own action set (e.g. Import + Requirements vs. just Import)
    // without the shared list component knowing about per-context document-type semantics.
    // `loading` drives this action's own spinner/label; `disabled` (defaults to `loading`'s
    // value) controls whether the button can be clicked — kept separate so e.g. the project
    // Import/Requirements pair can disable each other while either is in flight without both
    // spinning at once.
    export interface RecordingAction {
        label: string;
        icon: LucideIcon;
        variant?: 'primary' | 'outline';
        loading: (recording: Recording) => boolean;
        disabled?: (recording: Recording) => boolean;
        onClick: (recording: Recording, customPrompt: string) => void;
    }

    export interface ImportedTranscript {
        id: string;
        name: string;
        processed_at: string | null;
        metadata: {
            recording_id?: string;
            provider?: string;
            meeting_date?: string;
        };
        created_at: string;
    }

    // --- UI & STATE HELPERS ---
    export interface DocumentThread {
        root: ProjectDocument;
        children: ProjectDocument[];
    }

    export interface ProjectTaskGroup {
        project: Project & { client: { users: User[] } };
        tasks: Task[];
    }

    export interface DocumentVectorizedEvent {
        document: ProjectDocument;
    }

    export interface RequirementStatus {
        label: string;
        key: string;
        required: boolean;
        documents: ProjectDocument[];
        isUploaded: boolean;
    }

    export type AppPageProps<
        T extends Record<string, unknown> = Record<string, unknown>,
    > = T & {
        auth: Auth;
        name: string;
        sidebarOpen: boolean;
        currentOrganization?: Organization | null;
        requirementStatus: RequirementStatus[];
        pendingImportsCount: number;
        session: { lifetime_minutes: number };
        /** Set only for a temporary demo account (see DemoSandbox). */
        demo: { expires_at: string | null } | null;
        flash: {
            success: string | null;
            error: string | null;
            aiResults?: any;
            newClientId?: string | null;
        };
        [key: string]: unknown;
    };

    export interface AiTemplate {
        id: number;
        name: string;
        description: string | null;
        generation_brief: string | null;
        single_output: boolean;
        output_key: string | null;
        type: 'workflow' | 'org_extraction';
        system_prompt: string;
        user_prompt: string;
        created_at: string;
        updated_at: string;
    }
}

// Module-level exports
export interface BreadcrumbItem {
    title: string;
    href: string;
}
export type BreadcrumbItemType = BreadcrumbItem;

export interface NavItem {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon;
    isActive?: boolean;
    hidden?: boolean;
    children?: NavItem[];
    pendingBadge?: boolean;
}

export {};
