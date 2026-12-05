<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\AiKnowledgeDocument;
use App\Models\Broadcast;
use App\Models\Contact;
use App\Models\MessageTemplate;
use App\Models\Organization;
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
    public function __construct(
        private readonly AiKnowledgeService $knowledge,
        private readonly BroadcastService $broadcasts,
    ) {}

    public function index(Request $request, Organization $organization, string $directory): Response
    {
        $search = trim(mb_substr($request->string('search')->toString(), 0, 120));

        return Inertia::render('SuperAdmin/Organizations/Directory', [
            'organization' => $organization->only(['id', 'name']),
            'directory' => $directory,
            'filters' => ['search' => $search],
            'records' => Inertia::defer(function () use ($organization, $directory, $search) {
                $contacts = $directory === 'contacts';
                [$query, $columns, $name] = match ($directory) {
                    'contacts' => [Contact::query(), ['id', 'name', 'phone', 'email', 'company'], 'name'],
                    'tags' => [Tag::query(), ['id', 'name', 'color'], 'name'],
                    'templates' => [MessageTemplate::query()->setEagerLoads([]), ['id', 'name', 'status', 'meta_template_id', 'category', 'language', 'body_text', 'footer_text'], 'name'],
                    'broadcasts' => [Broadcast::query(), ['id', 'name', 'status', 'template_id', 'total', 'sent'], 'name'],
                    'knowledge' => [AiKnowledgeDocument::query(), ['id', 'title', 'content', 'source', 'is_active'], 'title'],
                };
                $query->forOwner($organization->owner_user_id);
                if ($search !== '') {
                    $query->where(function ($query) use ($contacts, $search, $name): void {
                        $query->where($name, 'like', "%{$search}%");
                        if ($contacts) {
                            $query->orWhere('phone', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%");
                        }
                    });
                }

                $records = $query->orderBy($name)->orderBy('id')
                    ->paginate($directory === 'knowledge' ? 10 : 25, $columns)->withQueryString();
                if ($directory === 'templates') {
                    $records->through(fn (MessageTemplate $template) => $template->setAppends([]));
                }

                return $records;
            }),
        ]);
    }

    public function store(Request $request, Organization $organization, string $directory): RedirectResponse
    {
        return $this->save($request, $organization, $directory);
    }

    public function update(Request $request, Organization $organization, string $directory, int $record): RedirectResponse
    {
        return $this->save($request, $organization, $directory, $record);
    }

    private function save(Request $request, Organization $organization, string $directory, ?int $id = null): RedirectResponse
    {
        $ownerId = (int) $organization->owner_user_id;

        AccountContext::runFor($ownerId, function () use ($request, $directory, $id, $ownerId): void {
            DB::transaction(function () use ($request, $directory, $id, $ownerId): void {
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
                        $data += ['user_id' => $request->user()->id, 'status' => 'DRAFT'];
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

                if (! $id) {
                    $data['user_id'] = $request->user()->id;
                }

                $contact->fill($data)->save();
            });
        });

        return back()->with('success', $id ? 'Record updated.' : 'Record created.');
    }

    public function destroy(Organization $organization, string $directory, int $record): RedirectResponse
    {
        AccountContext::runFor((int) $organization->owner_user_id, function () use ($directory, $record): void {
            DB::transaction(function () use ($directory, $record): void {
                if ($directory === 'templates') {
                    $template = MessageTemplate::query()->lockForUpdate()->findOrFail($record);
                    if ($template->status !== 'DRAFT' || $template->meta_template_id || $template->header_preview_path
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
