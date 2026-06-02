<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Tasks — Import / Export</title>
    <style>
        body { font-family: -apple-system, Segoe UI, Roboto, Arial, sans-serif; background:#f8fafc; color:#111827; margin:0; padding:32px; }
        .wrap { max-width: 820px; margin: 0 auto; }
        h1 { font-size: 22px; margin: 0 0 4px; }
        .sub { color:#6b7280; font-size:13px; margin-bottom:24px; }
        .card { background:#fff; border:1px solid #e5e7eb; border-radius:10px; padding:22px 24px; margin-bottom:18px; }
        .card h2 { font-size:15px; margin:0 0 6px; }
        .card p { font-size:13px; color:#374151; margin:0 0 12px; line-height:1.55; }
        .btn { display:inline-block; background:#10b981; color:#fff; border:none; border-radius:8px; padding:10px 18px; font-size:14px; font-weight:600; text-decoration:none; cursor:pointer; }
        .btn.secondary { background:#111827; }
        .btn.muted { background:#fff; color:#374151; border:1px solid #e5e7eb; }
        label.field { display:block; font-size:12px; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; margin:8px 0 4px; }
        select, input[type=file] { width:100%; padding:8px 10px; border:1px solid #e5e7eb; border-radius:6px; font-size:13px; background:#fff; }
        .row-actions { display:flex; gap:10px; margin-top:14px; flex-wrap:wrap; }
        .flash { background:#ecfdf5; border:1px solid #10b981; color:#065f46; padding:12px 14px; border-radius:8px; font-size:13px; margin-bottom:18px; }
        .err { background:#fef2f2; border:1px solid #ef4444; color:#991b1b; padding:12px 14px; border-radius:8px; font-size:13px; margin-bottom:18px; }
        .meta { font-size:12px; color:#6b7280; line-height:1.5; }
        code { background:#f1f5f9; padding:1px 5px; border-radius:4px; font-size:12px; }
        a.back { font-size:13px; color:#2563eb; text-decoration:none; }
    </style>
</head>
<body>
<div class="wrap">
    <a class="back" href="{{ url('/dashboard') }}">← Back to dashboard</a>
    <h1 style="margin-top:10px">Tasks — Import / Export</h1>
    <div class="sub">Workspace: <strong>{{ $workspace->name }}</strong> · Bulk-load audit findings as tasks into any project.</div>

    @if (session('status'))
        <div class="flash">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="err">{{ $errors->first() }}</div>
    @endif

    <div class="card">
        <h2>Import audit results as tasks (CSV)</h2>
        <p>Pick the target project, upload the CSV, and each row becomes a task in that project. Existing tasks with the same <code>title</code> in that project are updated instead of duplicated.</p>
        <form method="POST" action="{{ route('tasks.import') }}" enctype="multipart/form-data">
            @csrf
            <label class="field" for="project_id">Target project</label>
            <select id="project_id" name="project_id" required>
                <option value="">— select project —</option>
                @foreach ($projects as $p)
                    <option value="{{ $p->id }}">{{ $p->title }}</option>
                @endforeach
            </select>

            <label class="field" for="file">Audit CSV file</label>
            <input id="file" type="file" name="file" accept=".csv,text/csv" required>

            <div class="row-actions">
                <button type="submit" class="btn">⬆ Import tasks</button>
                <a class="btn muted" href="{{ route('tasks.template') }}">📥 Download blank template</a>
            </div>
        </form>
        <p class="meta" style="margin-top:14px">
            CSV columns: {{ implode(', ', \App\Http\Controllers\TaskController::CSV_COLUMNS) }}<br>
            <code>priority</code>: low | medium | high | critical (default: medium)<br>
            <code>category</code>: web | content | general (default: general)<br>
            <code>start_date</code> / <code>end_date</code>: any date format Carbon understands (e.g. <code>2026-06-01</code>)<br>
            <code>assigned_to_email</code> (optional): must be a workspace member's email
        </p>
    </div>

    <div class="card">
        <h2>Export existing tasks (CSV)</h2>
        <p>Download tasks for back-up, editing in Excel, or moving between environments.</p>
        <form method="GET" action="{{ route('tasks.export') }}">
            <label class="field" for="export_project_id">From project (optional — leave blank for all)</label>
            <select id="export_project_id" name="project_id">
                <option value="">All projects in this workspace</option>
                @foreach ($projects as $p)
                    <option value="{{ $p->id }}">{{ $p->title }}</option>
                @endforeach
            </select>
            <div class="row-actions">
                <button type="submit" class="btn secondary">⬇ Export tasks CSV</button>
            </div>
        </form>
    </div>
</div>
</body>
</html>
