<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Organization performance report</title>
<style>
    @page { margin: 30px 35px 48px; }
    body { color: #18352d; font: 10px 'DejaVu Sans', sans-serif; }
    h1, h2, h3, p { margin: 0 0 7px; }
    h1 { font-size: 24px; color: #083e2e; }
    h2 { font-size: 15px; color: #075e43; }
    h3 { font-size: 11px; }
    .muted { color: #4d675e; }
    .brand { border-bottom: 3px solid #0d9660; padding-bottom: 9px; margin-bottom: 15px; }
    .brand img { height: 34px; }
    .band { background: #e9f7ef; padding: 12px; margin: 12px 0; }
    .section { margin-top: 14px; }
    .kpi { border-spacing: 5px; width: 100%; table-layout: fixed; margin: 5px -5px; }
    .kpi td { background: #eaf6ef; padding: 10px; }
    .kpi strong { display: block; font-size: 17px; color: #075e43; }
    .visuals { width: 100%; border-spacing: 6px; table-layout: fixed; }
    .visuals td { border: 1px solid #dce9e3; padding: 8px; vertical-align: top; }
    .visuals img { width: 100%; height: 75px; }
    .data { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .data thead { display: table-header-group; }
    .data th { color: #fff; background: #075e43; text-align: left; }
    .data th, .data td { padding: 6px; overflow-wrap: break-word; border-bottom: 1px solid #dce9e3; }
    .data tr:nth-child(even) { background: #f2f8f5; }
    .page-break { page-break-before: always; }
</style>
</head>
<body>
@php($org = $report['organization'])
<div class="brand"><img src="{{ $logo }}" alt="WhatsApp CRM"></div>
<h1>Organization performance report</h1>
<p class="muted">{{ $report['workspace_scope'] ?? 'Super Admin reporting' }} · {{ $report['range']['from'] }} to {{ $report['range']['to'] }} ({{ $report['range']['timezone'] }})</p>
<div class="band">
    <h2>{{ $org['name'] }}</h2>
    @unless(isset($report['workspace_scope']))
        <p>Organization #{{ $org['id'] }} · {{ ucfirst($org['status']) }} · {{ number_format($org['users']) }} users</p>
        <div>Created {{ $org['created_at'] ?? 'Unavailable' }} · WhatsApp {{ $org['whatsapp_connected'] ? 'connected' : 'disconnected' }} · Plan {{ $org['plan'] ?? 'Unavailable' }}</div>
    @endunless
</div>
<h2>Executive summary</h2>
<p>{{ number_format($report['metrics']['messages']['current']) }} messages were recorded in the report scope during this period. Delivery and read rates use outbound attempts. Delivered includes read messages.</p>
<table class="kpi"><tbody>
@foreach(array_chunk(array_keys($labels), 4) as $keys)
<tr>@foreach($keys as $key)
    @php($value = $report['metrics'][$key]['current'])
    <td>{{ $labels[$key] }}<strong>{{ $value === null ? 'Unavailable' : ($key === 'delivery_rate' ? $value.'%' : number_format($value)) }}</strong></td>
@endforeach</tr>
@endforeach
</tbody></table>
<p class="muted">Read rate {{ $report['read_rate'] === null ? 'Unavailable' : $report['read_rate'].'%' }}@unless(isset($report['workspace_scope'])) · Contacts measured at the end of the period.@endunless</p>
<h2 class="section">Messaging activity</h2>
<table class="visuals"><tr>
    <td><h3>Daily message activity</h3><img src="{{ $charts[0] }}" alt="Daily message activity"><div class="muted">{{ $report['range']['from'] }} to {{ $report['range']['to'] }}</div></td>
    <td><h3>Outbound delivery</h3><img src="{{ $charts[1] }}" alt="Outbound delivery"><div>Delivered {{ number_format($report['delivery']['delivered']) }} · Failed {{ number_format($report['delivery']['failed']) }} · Awaiting {{ number_format($report['delivery']['awaiting']) }}</div></td>
</tr></table>
<h2 class="section">{{ isset($report['workspace_scope']) ? 'Messages by direction' : 'Messages by module' }}</h2>
<table class="data"><thead><tr><th>{{ isset($report['workspace_scope']) ? 'Direction' : 'Module' }}</th><th>Messages</th></tr></thead><tbody>
@forelse($report['channels'] as $channel => $count)
    <tr><td>{{ $channel }}</td><td>{{ number_format($count) }}</td></tr>
@empty
    <tr><td colspan="2">No messages recorded in this period.</td></tr>
@endforelse
</tbody></table>

@unless(isset($report['workspace_scope']))
<h2 class="page-break">Campaigns, integrations and failures</h2>
<table class="visuals"><tr>
    <td><h3>Broadcasts delivered</h3><img src="{{ $charts[2] }}" alt="Broadcast performance"><div class="muted">Recent campaigns in table order</div></td>
    <td><h3>API requests</h3><img src="{{ $charts[3] }}" alt="API usage"><div>Successful {{ number_format($report['api']['successful']) }} · Failed {{ number_format($report['api']['failed']) }} · Other {{ number_format($report['api']['unconfirmed']) }}</div></td>
</tr></table>
<h2 class="section">Recent broadcasts</h2>
<table class="data"><thead><tr><th>Campaign</th><th>Recipients</th><th>Delivered</th><th>Failed</th><th>Delivery rate</th></tr></thead><tbody>
@forelse($report['broadcasts'] as $row)
    <tr><td>{{ $row['name'] }}</td><td>{{ number_format($row['recipients']) }}</td><td>{{ number_format($row['delivered']) }}</td><td>{{ number_format($row['failed']) }}</td><td>{{ $row['delivery_rate'] === null ? 'Unavailable' : $row['delivery_rate'].'%' }}</td></tr>
@empty
    <tr><td colspan="5">No broadcasts recorded in this period.</td></tr>
@endforelse
</tbody></table>
<h2 class="section">Top templates</h2>
<table class="data"><thead><tr><th>Template</th><th>Used</th><th>Delivered</th><th>Delivery rate</th></tr></thead><tbody>
@forelse($report['templates'] as $row)
    <tr><td>{{ $row['template_name'] }}</td><td>{{ number_format($row['used']) }}</td><td>{{ number_format($row['delivered']) }}</td><td>{{ $row['delivery_rate'] === null ? 'Unavailable' : $row['delivery_rate'].'%' }}</td></tr>
@empty
    <tr><td colspan="4">No template usage recorded in this period.</td></tr>
@endforelse
</tbody></table>
<h2 class="section">Message failure summary</h2>
<table class="data"><thead><tr><th>Error code</th><th>Occurrences</th></tr></thead><tbody>
@forelse($report['errors'] as $row)
    <tr><td>{{ $row->code ?: 'Unavailable' }}</td><td>{{ number_format($row->total) }}</td></tr>
@empty
    <tr><td colspan="2">No failed messages recorded in this period.</td></tr>
@endforelse
</tbody></table>
<p class="section muted">API counts cover recorded message and enquiry requests. Broadcast recipient logs and integration test audit records are excluded.</p>
@endunless
</body>
</html>
