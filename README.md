# Aayojan AI Ping

WhatsApp CRM built with Laravel, React, MySQL and the WhatsApp Cloud API.

## Requirements

- PHP 8.2+, Composer
- Node.js 22+, npm
- MySQL

## Local setup (PowerShell)

```powershell
composer install
npm ci
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
```

Start MySQL and create the database named by `DB_DATABASE` in `.env`. Set the database connection, `QUEUE_CONNECTION=database`, `APP_URL=http://127.0.0.1:8000`, and `SESSION_SECURE_COOKIE=false` for local HTTP. Use `MAIL_MAILER=log` to read signup verification links in the local Laravel log, then run:

```powershell
php artisan key:generate # new installs only; preserve an existing APP_KEY
php artisan migrate
npm run build
php artisan app:make-admin owner@example.com --role=owner
```

Start each command in its own terminal:

```powershell
php artisan serve
php artisan queue:work database --queue=inbound,default --sleep=1 --tries=3 --timeout=60
php artisan reverb:start
php artisan schedule:work
```

Open <http://127.0.0.1:8000>. The queue worker is required for broadcasts and other background jobs, including contact imports. Imports run in the background and report progress in the Contacts page. Keep `DB_QUEUE_RETRY_AFTER` at 960 seconds or higher so long imports are not reserved twice. For frontend hot reload, use `npm run dev` instead of `npm run build`.

## Production deployment

- Serve only `public/` over HTTPS. Set the canonical HTTPS `APP_URL`, `APP_ENV=production`, `APP_DEBUG=false`, and `SESSION_SECURE_COOKIE=true`. Keep the existing `APP_KEY`. On a reverse-proxy deployment, restrict access to the origin and configure `CRM_TRUSTED_PROXIES` with the trusted proxy addresses or CIDRs. Render defaults to trusting its managed proxy.
- Set `REVERB_ALLOWED_ORIGINS` to the approved web hostnames and configure SMTP before enabling public registration. New workspace owners must verify their email before accessing the workspace.
- Keep Laravel private storage on a persistent volume accessible to the web process and queue worker. Size it for incoming and outgoing attachments, imports, and temporary queue uploads. Set `CRM_OUTGOING_ATTACHMENT_QUOTA_MB` to a per-workspace budget that fits the deployment and monitor disk capacity. Use the same shared storage across web and worker instances.
- Deploy the code and built React assets together. Run `php artisan migrate --force`, rebuild Laravel's config, route, and view caches, and restart the queue worker and Reverb. Run the scheduler every minute. The supplied Docker image builds the assets and starts the background processes through its entrypoint.
- Custom AI provider URLs must use public HTTPS on port 443.

## External enquiry API

Create an API key under **Settings → API Integration** and grant it the
`enquiries:send` permission. Add an active template mapping for each enquiry type
on that key. For each request, send `Authorization: Bearer <API_KEY>` and
`Accept: application/json`. For a POST, also send `Content-Type: application/json`.
Keep the key in the external application's server-side configuration.

`POST /api/v1/enquiries`

```json
{
  "enquiry_id": "ENQ-1001",
  "enquiry_type": "new_enquiry",
  "name": "Aditya",
  "phone": "919876543210"
}
```

| Field | Requirement |
| --- | --- |
| `enquiry_id` | Required. Up to 100 letters, digits, dots, hyphens, or underscores. Use a unique ID per workspace, across API keys. |
| `enquiry_type` | Required. Up to 100 lowercase letters, digits, hyphens, or underscores. Must match an active mapping on the key. |
| `phone` | Required. Full international number with country code. The API accepts digits or a leading `+` and common separators. |
| `name` | Required when a template slot maps to `name`. Otherwise optional. Maximum 255 characters. |
| `variables` | Required when the mapping calls for custom values. Use an object such as `{"reference":"A123"}`. Up to 50 text values of 1,024 characters each. |
| `branch`, `course` | Existing optional fields of up to 255 characters. Supply them if mapped to required template variables. |

A named slot such as `{{name}}` resolves to `name` by default. Other named slots
default to the matching field in `variables` unless explicitly mapped. For
positional templates, configure the parameter against the request field, such as
`body.1 → name` or `body.2 → variables.reference`. Header and dynamic button values
use their own mappings. Use `GET /api/v1/enquiry-types?include=fields` to discover
the active enquiry types and required fields for the key. Choose an approved
template and language on a connected sender. Upload any required media header
in the CRM before issuing requests.

A valid submission returns **202 Accepted** after Laravel commits the database
queue record.

```json
{
  "data": {
    "message_id": 123,
    "whatsapp_message_id": null,
    "conversation_id": 45,
    "contact_id": 67,
    "enquiry_id": "ENQ-1001",
    "enquiry_type": "new_enquiry",
    "template_name": "enquiry_confirmation",
    "status": "queued"
  }
}
```

Track it with `GET /api/v1/enquiries/ENQ-1001` using the submitting key, or
`GET /api/v1/message-status?message_id=123` with the same key and the
`messages:read` permission. The enquiry lookup also works if the POST response was
lost. A status response after a delivery receipt looks like this.

```json
{
  "data": {
    "enquiry_id": "ENQ-1001",
    "message_id": 123,
    "whatsapp_message_id": "wamid.example",
    "status": "delivered",
    "status_at": "2026-12-10T08:00:00.000000Z",
    "error_code": null,
    "error_reason": null
  }
}
```

Statuses include `queued`, `processing`, `accepted` or `sent`, `delivered`, `read`,
`failed`, and `cancelled`. A `pending` status means Meta has held the message or
the worker could not confirm the provider outcome. Delivery and read statuses
come from Meta webhooks.

| HTTP status | Error |
| --- | --- |
| 400 | `bad_request` for invalid input. The response includes field errors. |
| 401 | `unauthorized` for an invalid, expired, revoked, or inactive key. |
| 403 | `forbidden` when the key lacks the endpoint's permission. |
| 404 | `enquiry_not_found` or `message_not_found` for an ID unavailable to this API key. |
| 409 | `duplicate_enquiry` for an already used workspace enquiry ID. Look up the original ID with the submitting key. |
| 422 | `mapping_not_found`, `template_unavailable`, `sender_unavailable`, `template_media_unavailable`, `missing_template_variables`, or `template_parameters_invalid`. Fix the mapping, sender, or indicated request fields. |
| 429 | `rate_limited`. Wait for the number of seconds in the `Retry-After` header. |
| 500 | `temporary_unavailable`. Look up the enquiry before retrying with the same ID. |

## Message Queue

Run the Laravel migrations before serving the new screens, then restart the
database queue workers so they pick up the cancellation checks. The scheduled
broadcast dispatcher continues to use Laravel's scheduler. Reverb sends queue
change notifications when configured, with periodic refreshes while the queue
screen is visible. Worker heartbeats and job activity are shown in Super Admin.

Workspace roles use the **Message Queue → View** and **Message Queue → Manage**
permissions. Grant access using the existing organization entitlement and role
controls. **Manage** enables eligible retries and cancellation. The migration
adds organization entitlements based on the existing Broadcasts View and Send
entitlements. Members need their own role grants.

Deleting a broadcast archives it and cancels pending recipients. The queue
screen retains recipient and delivery history. A submission already in progress
at Meta can complete. Messages with an uncertain provider outcome are held for
reconciliation. Failed queued inbox messages that used a staged attachment must
be resent from the inbox with the attachment.

## WhatsApp Automations

Open **Automations > Chatbot Flows** to open or create a draft. Drag an output
handle to the next node's input. Each reply option and condition branch has its
own output. The plus button beside an output adds a connected node. Double-click
a node to edit its configuration. Hold Shift and drag across the canvas to
select a group, or use Ctrl+A. The viewport is saved with the draft.

Configure the trigger, account, priority, timeout, and fallback in **Settings**.
Lower priority numbers win. **Test flow** opens a sample conversation and
shows the path returned by the simulator without sending WhatsApp messages.
Publishing freezes a new version. Activate it in **Settings** to accept new
sessions. **Executions** shows authorized users the saved version and recorded
path for a session.

The webhook saves the inbound message and atomically enqueues an automation job
on the CRM database. The worker locks the conversation, deduplicates the
inbound event, and either resumes a session or picks the first matching active
flow. Session work uses the pinned graph, including its option connections.
Each interactive prompt gets fresh reply IDs. Sends use the existing Laravel
database queue and are processed in order within the session. The worker
checks the active session before submitting to Meta and stops on an
unconfirmed provider outcome. A session's captured variables are encrypted.

Deactivation stops new sessions. Existing sessions continue on their
published version. Removing the workspace's Automations entitlement stops
execution and new submissions. Deletion archives an inactive flow once its
open and held sessions are finished. Execution history remains available.
Ordinary Inbox agent replies hold a running chatbot. Use a Human Handover
node to assign an active Inbox agent and hold the session. An optional next
connection lets an authorized operator resume from that node. End
Conversation closes the Inbox conversation and completes the automation.
The existing Inbox assignment service supports individual users.

### Access and operation

Super Admin can configure the organization's Automations entitlements in the
existing organization permissions controls. The platform Automations page is
read-only. Workspace roles use these permissions.

| Permission | Access |
| --- | --- |
| `automations.view` | Overview and flow list |
| `automations.create` | Create and duplicate drafts |
| `automations.edit` | Edit and save drafts |
| `automations.delete` | Archive inactive flows with no open sessions |
| `automations.publish` | Publish an immutable version |
| `automations.activate` | Activate or deactivate a flow |
| `automations.sessions` | View sessions |
| `automations.logs` | View execution history |
| `automations.manage` | Start, resume, or terminate sessions |

The queue must use the same database connection as the CRM. Keep the
existing default database queue worker and scheduler running. Reverb is
optional for the monitoring refresh, which also works through periodic
updates. Media nodes use HTTPS links accessible to Meta. Template nodes use
approved workspace templates and their configured reusable header media.
Non-template nodes can send only within the existing 24-hour customer
service window.

For an existing deployment, build the React bundle, apply the additive
migration, and restart the worker. Keep the worker's current queue names
if they differ from this example. Restart any long-running scheduler or
Reverb service through the existing process supervisor after deployment.

```sh
npm run build
php artisan migrate --force
php artisan queue:restart
# Existing supervisor worker command
php artisan queue:work database --queue=inbound,default --sleep=1 --tries=3 --timeout=60
# Existing scheduler entry, once per minute
php artisan schedule:run
```

### Implementation map

| Area | Files |
| --- | --- |
| Engine and graph validation | `app/Services/Automation/AutomationEngine.php`, `app/Services/Automation/FlowGraph.php`, `app/Jobs/RunAutomation.php` |
| Database | `database/migrations/2026_12_10_000010_create_automation_tables.php`, `app/Models/Automation{Flow,Version,Session,Event}.php` |
| API and Reverb | `app/Http/Controllers/Api/AutomationController.php`, `app/Events/AutomationChanged.php`, `routes/{api,web,super-admin,channels}.php` |
| Existing integration points | `WhatsappWebhookController.php`, `MessagingService.php`, `SendInboxMessage.php`, `bootstrap/app.php`, the role catalog, and sidebar navigation |
| Browser UI | `resources/js/pages/AutomationsPage.jsx`, `resources/js/admin/pages/Automations.jsx`, `resources/js/components/automation/`, `resources/js/styles/automations.css` |
| Automated verification | `tests/automations-smoke.php` exercises signed webhooks, database queue jobs, published versions, replies, delays, handover, failure handling, and authorization with mocked Meta responses. |
