<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title }} — Attendify</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            background: #f4f6fb;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            color: #0f172a;
        }
        .card {
            width: 100%;
            max-width: 480px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 32px 28px;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.06);
            text-align: center;
        }
        .badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 56px;
            height: 56px;
            border-radius: 999px;
            font-size: 26px;
            font-weight: 700;
            margin-bottom: 18px;
        }
        .badge-ok {
            background: #dcfce7;
            color: #15803d;
        }
        .badge-err {
            background: #fee2e2;
            color: #b91c1c;
        }
        h1 {
            margin: 0 0 10px;
            font-size: 22px;
            line-height: 1.3;
        }
        p {
            margin: 0 0 18px;
            font-size: 15px;
            line-height: 1.6;
            color: #475569;
        }
        .meta {
            margin: 0 0 22px;
            padding: 12px 14px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            font-size: 13px;
            color: #334155;
            word-break: break-word;
        }
        .btn {
            display: inline-block;
            padding: 12px 22px;
            border-radius: 10px;
            background: #2563eb;
            color: #ffffff;
            text-decoration: none;
            font-size: 15px;
            font-weight: 600;
        }
        .btn:hover {
            background: #1d4ed8;
        }
    </style>
</head>
<body>
    <main class="card">
        <div class="badge {{ $success ? 'badge-ok' : 'badge-err' }}" aria-hidden="true">
            {{ $success ? '✓' : '!' }}
        </div>
        <h1>{{ $title }}</h1>
        <p>{{ $message }}</p>

        @if (!empty($email))
            <div class="meta">
                <strong>Account:</strong> {{ $email }}
                @if (!empty($roleLabel))
                    <br><strong>Role:</strong> {{ $roleLabel }}
                @endif
            </div>
        @endif

        <a class="btn" href="{{ $appUrl }}">Open Attendify Portal</a>
    </main>
</body>
</html>
