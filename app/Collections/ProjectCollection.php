<?php

namespace App\Collections;

use App\Models\DocumentTypeDefinition;
use App\Models\Project;
use Illuminate\Database\Eloquent\Collection;

/**
 * @extends Collection<int|string, Project>
 */
class ProjectCollection extends Collection
{
    /**
     * For the Index/Main Dashboard list.
     * Loads just enough to show the project cards.
     */
    public function withSummary(): self
    {
        return $this->load(['client', 'documents']);
    }

    /**
     * For the "Project Show" page.
     * Loads the full tree needed for the AI transformation pipeline.
     */
    public function withFullPipeline(): self
    {
        return $this->load([
            'client.users',
            'lifecycleTemplate.lifecycleSteps',
            'currentLifecycleStep',
            'kanbanColumns',
            'categories',
            'parent.categories',
            'tasks' => fn ($q) => $q->with(['assignee', 'comments.user'])->orderBy('created_at', 'asc'),
            'documents' => fn ($q) => $q->with([
                'creator', 'editor', 'assignee', 'categories',
                'tasks' => fn ($t) => $t->with(['assignee', 'comments.user'])->orderBy('created_at', 'asc'),
            ])->orderBy('created_at', 'desc'),
        ])->each(fn (Project $p) => $p->withResolvedFamilyCategories());
    }

    /**
     * For the All Tasks board: the switcher context plus each project's task documents only
     * (whichever types its organization's catalog flags is_task), without comments — the task
     * sheet fetches a task's comments when it opens.
     */
    public function withDashboardContext(): self
    {
        $this->withSwitcherContext();

        $organizationIds = $this->map(fn (Project $project) => $project->organization_id)->unique();

        foreach ($organizationIds as $organizationId) {
            $taskTypes = DocumentTypeDefinition::catalogForOrganization($organizationId)
                ->filter(fn (DocumentTypeDefinition $definition) => $definition->is_task)
                ->keys()
                ->all();

            $this->filter(fn (Project $project) => $project->organization_id === $organizationId)->load([
                'documents' => fn ($q) => $q->whereIn('type', $taskTypes)
                    ->with(['assignee', 'creator', 'categories'])
                    ->latest(),
            ]);
        }

        return $this;
    }

    /**
     * For a project list shown alongside one open project (the project page's switcher):
     * everything a task sheet needs to look up about a task's project (columns, tags,
     * assignable users), but none of the projects' documents.
     */
    public function withSwitcherContext(): self
    {
        return $this->load([
            'lifecycleTemplate.lifecycleSteps',
            'currentLifecycleStep',
            'client.users',
            'client.organization.users',
            'client.organization.invitations',
            'kanbanColumns',
            'categories',
            'parent.categories',
        ])->each(fn (Project $p) => $p->withResolvedFamilyCategories());
    }

    public function findCurrent(?string $id): ?Project
    {
        return $id ? $this->where('id', $id)->first() : $this->first();
    }

    /**
     * Intelligent current project resolver.
     * Handles the fallback to the first project if the ID is missing or invalid.
     */
    public function resolveCurrent(?string $id): ?Project
    {
        $current = $id ? $this->where('id', $id)->first() : null;

        return $current ?: $this->first();
    }

    /**
     * Return kanban data keyed by project ID for use as swimlanes.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function asKanbanData(): array
    {
        $kanbanData = [];

        foreach ($this as $project) {
            $kanbanData[(string) $project->id] = $project->getKanbanDocuments()->all();
        }

        return $kanbanData;
    }
}
