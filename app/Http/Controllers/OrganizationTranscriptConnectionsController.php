<?php

namespace App\Http\Controllers;

use App\Enums\TranscriptContentPreference;
use App\Enums\TranscriptSource;
use App\Http\Requests\StoreTranscriptConnectionRequest;
use App\Models\Organization;
use App\Models\Project;
use App\Models\TranscriptConnection;
use App\Models\User;
use App\Services\TranscriptWebhooks\TranscriptWebhookAdapterResolver;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Connects a meeting notetaker to one project. The user pastes their own API key and this
 * registers Projector's ingest URL with the vendor and stores the signing secret it returns. Only
 * for a vendor with no API to register with are the URL and secret shown, once. Lives on the Configuration tab
 * beside the Dropbox folder bindings, which bind an outside source to a project the same way.
 */
class OrganizationTranscriptConnectionsController extends Controller
{
    public function store(StoreTranscriptConnectionRequest $request, Organization $organization, TranscriptWebhookAdapterResolver $adapters): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $project = Project::visibleTo($user, $organization->id)
            ->whereKey($request->string('project_id')->toString())
            ->firstOrFail();

        $source = TranscriptSource::from($request->string('source')->toString());
        $apiKey = $request->string('api_key')->trim()->toString();
        $token = Str::random(48);
        $destinationUrl = route('api.v1.ingest.transcripts', ['source' => $source->value, 'token' => $token]);

        try {
            $webhook = $adapters->for($source)->register($apiKey, $destinationUrl);
        } catch (RequestException $e) {
            Log::warning('Failed to register meeting notetaker webhook', [
                'organization_id' => $organization->id,
                'source' => $source->value,
                'status' => $e->response->status(),
            ]);

            return back()->withErrors([
                'api_key' => match (true) {
                    in_array($e->response->status(), [401, 403], true) => "{$source->label()} didn't accept that API key.",
                    $e->response->status() === 404 => "{$source->label()} webhooks aren't available for that account.",
                    $e->response->status() === 429 || $e->response->serverError() => "{$source->label()} couldn't be reached. Try again in a moment.",
                    default => "{$source->label()} refused to register the webhook.",
                },
            ]);
        } catch (Throwable $e) {
            Log::warning('Failed to register meeting notetaker webhook', [
                'organization_id' => $organization->id,
                'source' => $source->value,
                'message' => $e->getMessage(),
            ]);

            return back()->withErrors(['api_key' => "{$source->label()} couldn't be reached. Try again in a moment."]);
        }

        TranscriptConnection::create([
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'source' => $source,
            'token_hash' => TranscriptConnection::hashToken($token),
            'signing_secret' => $webhook['secret'],
            'api_key' => $apiKey,
            'vendor_webhook_id' => $webhook['id'],
            'content_preference' => TranscriptContentPreference::from($request->string('content_preference')->toString()),
            'created_by_user_id' => $user->id,
        ]);

        $redirect = to_route('organizations.index', ['org' => $organization->id, 'tab' => 'configuration']);

        if ($source->registersWebhook()) {
            return $redirect->with('status', 'transcript-connection-added');
        }

        // Encrypted because sessions are stored unencrypted, and the URL's token is never stored.
        return $redirect
            ->with('status', 'transcript-connection-setup')
            ->with('transcriptSetup', Crypt::encrypt([
                'organization_id' => $organization->id,
                'source' => $source->value,
                'url' => $destinationUrl,
                'secret' => $webhook['secret'],
            ]));
    }

    public function destroy(Organization $organization, TranscriptConnection $connection, TranscriptWebhookAdapterResolver $adapters): RedirectResponse
    {
        Gate::authorize('update', $organization);

        abort_unless($connection->organization_id === $organization->id, 404);

        $adapters->for($connection->source)->unregister($connection);

        $connection->delete();

        return to_route('organizations.index', ['org' => $organization->id, 'tab' => 'configuration'])->with('status', 'transcript-connection-removed');
    }
}
