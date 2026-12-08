<?php

// Ye selected organization ke contacts, templates aur doosre CRM records manage karta hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\TemplateController;
use App\Models\AiKnowledgeDocument;
use App\Models\Broadcast;
use App\Models\Contact;
use App\Models\MessageTemplate;
use App\Models\Organization;
use App\Models\QuickReply;
use App\Models\Tag;
use App\Services\AiKnowledgeService;
use App\Services\BroadcastService;
use App\Support\AccountContext;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DirectoryController extends Controller
{
    // CRM directory ke dependencies leta hai.
    public function __construct(
        private readonly AiKnowledgeService $knowledge,
        private readonly BroadcastService $broadcasts,
    ) {}

    // Selected organization ki CRM directory list deta hai.
    public function index(Request $request, Organization $organization, string $directory, \App\Services\SuperAdmin\OrganizationService $organizations): Response
    {

        return Inertia::render('SuperAdmin/Organizations/Directory', [
            'organization' => $organization->only(['id', 'name']),
            'organizationContext' => $organizations->context($organization),
            'directory' => $directory,
            'records' => Inertia::defer(function () use ($organization, $directory) {
                [$query, $columns, $name] = match ($directory) {
                    'contacts' => [Contact::query(), ['id', 'name', 'phone', 'email', 'company'], 'name'],
                    'tags' => [Tag::query(), ['id', 'name', 'color'], 'name'],
                    'templates' => [MessageTemplate::query()->setEagerLoads([]), ['id', 'name', 'status', 'meta_template_id', 'category', 'language', 'body_text', 'footer_text'], 'name'],
                    'broadcasts' => [Broadcast::query(), ['id', 'name', 'status', 'template_id', 'total', 'sent'], 'name'],
                    'knowledge' => [AiKnowledgeDocument::query(), ['id', 'title', 'content', 'source', 'is_active'], 'title'],
                    'quick-replies' => [QuickReply::query()->where('is_global', true)->where('kind', 'text'), ['id', 'title', 'body'], 'title'],
                };
                $query->forOwner($organization->owner_user_id);
                $records = $query->orderByDesc('id')
                    ->paginate($directory === 'knowledge' ? 10 : 25, $columns)->withQueryString();
                if ($directory === 'templates') {
                    $records->through(fn (MessageTemplate $template) => $template->setAppends([]));
                }

                return $records;
            }),
        ]);
    }

    // Selected directory mein naya record save karta hai.
    public function store(Request $request, Organization $organization, string $directory): RedirectResponse
    {
        return $this->save($request, $organization, $directory);
    }

    // Organization ke WhatsApp templates Meta se sync karta hai.
    public function syncTemplates(Organization $organization, TemplateController $templates): RedirectResponse
    {
        abort_unless($organization->status === Organization::STATUS_ACTIVE, 409, 'Activate the organization before synchronizing templates.');
        $result = AccountContext::runFor((int) $organization->owner_user_id, fn () => $templates->sync());

        return $result->isSuccessful()
            ? back()->with('success', 'Meta templates synchronized: '.(int) ($result->getData()->count ?? 0).'.')
            : back()->withErrors(['sync' => 'Templates could not be synchronized. Check the selected workspace WhatsApp connection.']);
    }

    // Selected broadcast ke recipients dikhata hai.
    public function recipients(Request $request, Organization $organization, int $record, \App\Services\SuperAdmin\OrganizationService $organizations): Response
    {
        $broadcast = Broadcast::query()->forOwner($organization->owner_user_id)->findOrFail($record, ['id', 'name', 'status']);
        $status = $request->string('status')->limit(25, '')->toString();
        $query = DB::table('broadcast_recipients')->where('owner_id', $organization->owner_user_id)
            ->where('broadcast_id', $broadcast->id);
        $totals = (clone $query)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $recipients = $query
            ->when($status !== '', fn ($rows) => $rows->where('status', $status))
            ->orderByDesc('id')->paginate(25, ['id', 'contact_id', 'status', 'sent_at'])->withQueryString();

        return Inertia::render('SuperAdmin/Organizations/BroadcastRecipients', [
            'organizationContext' => $organizations->context($organization),
            'broadcast' => $broadcast,
            'totals' => $totals,
            'recipients' => $recipients,
            'status' => $status,
        ]);
    }

    // Selected organization ka directory record update karta hai.
    public function update(Request $request, Organization $organization, string $directory, int $record): RedirectResponse
    {
        return $this->save($request, $organization, $directory, $record);
    }

    // Directory input validate karke record save karta hai.
    private function save(Request $request, Organization $organization, string $directory, ?int $id = null): RedirectResponse
    {
        $ownerId = (int) $organization->owner_user_id;

        AccountContext::runFor($ownerId, function () use ($request, $directory, $id, $ownerId): void {
            DB::transaction(function () use ($request, $directory, $id, $ownerId): void {
                if ($directory === 'quick-replies') {
                    $reply = $id
                        ? QuickReply::query()->where('is_global', true)->where('kind', 'text')->lockForUpdate()->findOrFail($id)
                        : new QuickReply(['user_id' => $ownerId, 'is_global' => true, 'kind' => 'text']);
                    $reply->fill($request->validate([
                        'title' => ['required', 'string', 'max:255'],
                        'body' => ['required', 'string', 'max:5000'],
                    ]))->save();

                    return;
                }

                if ($directory === 'templates') {
                    $template = $id ? MessageTemplate::query()->lockForUpdate()->findOrFail($id) : new MessageTemplate;
                    if ($id && ($template->status !== 'DRAFT' || $template->meta_template_id)) {
                        throw ValidationException::withMessages(['record' => 'Only local draft templates can be edited here.']);
                    }

                    $unique = Rule::unique('message_templates', 'name');
                    $data = $request->validate([
                        'name' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9_]+$/', $id ? $unique->ignore($id) : $unique],
                        'category' => ['required', Rule::in(['UTILITY', 'MARKETING', 'AUTHENTICATION'])],
                        'language' => ['required', 'string', 'max:20'],
                        'body_text' => ['required', 'string', 'max:4096'],
                        'footer_text' => ['nullable', 'string', 'max:2048'],
                    ]);
                    if (! $id) {
                        $data += ['status' => 'DRAFT'];
                    }
                    $template->fill($data)->save();

                    return;
                }

                if ($directory === 'broadcasts') {
                    $broadcast = $id ? Broadcast::query()->lockForUpdate()->findOrFail($id) : null;
                    if ($broadcast && $broadcast->status !== 'draft') {
                        throw ValidationException::withMessages(['record' => 'Only draft broadcasts can be edited here.']);
                    }
                    $data = $request->validate([
                        'name' => ['required', 'string', 'max:120'],
                        'template_id' => ['required', 'integer', Rule::exists('message_templates', 'id')->where('owner_id', $ownerId)],
                    ]);
                    if ($broadcast) {
                        $broadcast->update($data);
                    } else {
                        $this->broadcasts->create($data + ['audience' => ['type' => 'all']], $request->user()->id);
                    }

                    return;
                }

                if ($directory === 'knowledge') {
                    $document = $id ? AiKnowledgeDocument::query()->lockForUpdate()->findOrFail($id) : null;
                    $data = $request->validate([
                        'title' => ['required', 'string', 'max:200'],
                        'content' => ['required', 'string', 'max:100000'],
                        'source' => ['nullable', 'string', 'max:255'],
                        'is_active' => ['required', 'boolean'],
                    ]);
                    if ($document) {
                        if ($document->content !== $data['content']) {
                            $document->chunks()->delete();
                        }
                        $this->knowledge->update($document, $data);
                    } else {
                        $this->knowledge->create($data);
                    }

                    return;
                }

                if ($directory === 'tags') {
                    $tag = $id ? Tag::query()->lockForUpdate()->findOrFail($id) : new Tag;
                    $unique = Rule::unique('tags', 'name')->where('owner_id', $ownerId);
                    $tag->fill($request->validate([
                        'name' => ['required', 'string', 'max:255', $id ? $unique->ignore($id) : $unique],
                        'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
                    ]))->save();

                    return;
                }

                $contact = $id ? Contact::query()->lockForUpdate()->findOrFail($id) : new Contact;
                $data = $request->validate([
                    'name' => ['nullable', 'string', 'max:255'],
                    'phone' => [$id ? 'nullable' : 'required', 'string', 'max:50'],
                    'email' => ['nullable', 'email', 'max:255'],
                    'company' => ['nullable', 'string', 'max:255'],
                ]);

                if (($data['phone'] ?? null) !== $contact->phone) {
                    $normalized = Phone::normalize($data['phone'] ?? '');
                    if (! $normalized || Contact::query()->where('phone_normalized', $normalized)
                        ->when($id, fn ($query) => $query->whereKeyNot($id))->exists()) {
                        throw ValidationException::withMessages(['phone' => 'Enter a valid phone number unique to this organization.']);
                    }
                    $data['phone_normalized'] = $normalized;
                }

                $contact->fill($data)->save();
            });
        });

        return back()->with('success', $id ? 'Record updated.' : 'Record created.');
    }

    // Selected organization ka directory record delete karta hai.
    public function destroy(Organization $organization, string $directory, int $record): RedirectResponse
    {
        AccountContext::runFor((int) $organization->owner_user_id, function () use ($directory, $record): void {
            DB::transaction(function () use ($directory, $record): void {
                if ($directory === 'quick-replies') {
                    QuickReply::query()->where('is_global', true)->where('kind', 'text')->lockForUpdate()->findOrFail($record)->delete();

                    return;
                }

                if ($directory === 'templates') {
                    $template = MessageTemplate::query()->lockForUpdate()->findOrFail($record);
                    if ($template->status !== 'DRAFT' || $template->meta_template_id || $template->header_preview_path || $template->header_media_version
                        || Broadcast::query()->where('template_id', $record)->exists()
                        || DB::table('enquiry_template_mappings')->where('message_template_id', $record)->exists()) {
                        throw ValidationException::withMessages(['record' => 'Only unused local drafts without preview media can be deleted here.']);
                    }
                    $template->delete();

                    return;
                }

                if ($directory === 'broadcasts') {
                    $broadcast = Broadcast::query()->lockForUpdate()->findOrFail($record);
                    if ($broadcast->status !== 'draft' || $broadcast->recipients()->exists()) {
                        throw ValidationException::withMessages(['record' => 'Only drafts without delivery history can be deleted here.']);
                    }
                    $broadcast->delete();

                    return;
                }

                if ($directory === 'knowledge') {
                    $this->knowledge->delete(AiKnowledgeDocument::query()->lockForUpdate()->findOrFail($record));

                    return;
                }

                if ($directory === 'tags') {
                    Tag::query()->lockForUpdate()->findOrFail($record)->delete();

                    return;
                }

                $contact = Contact::query()->lockForUpdate()->findOrFail($record);
                if ($contact->conversations()->exists() || $contact->notes()->exists() ||
                    DB::table('broadcast_recipients')->where('contact_id', $contact->id)->exists()) {
                    throw ValidationException::withMessages(['record' => 'This contact has CRM history and cannot be deleted here.']);
                }

                $contact->delete();
            });
        });

        return back()->with('success', 'Record deleted.');
    }
}
