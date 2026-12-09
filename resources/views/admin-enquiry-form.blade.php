<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Admin Enquiry Form</title>
    <style>
        body { margin: 0; background: #f3f8f5; }
        .enquiry-boot { margin: 0 auto; padding: 16vh 20px; text-align: center; color: #17362a; font: 15px/1.6 system-ui, sans-serif; }
        #admin-enquiry-form:not(:empty) + .enquiry-boot { display: none; }
        .enquiry-boot a { color: #087856; }
    </style>
    @viteReactRefresh
    @vite('resources/js/admin-enquiry-form.jsx')
</head>
<body>
    <div id="admin-enquiry-form" data-endpoint="{{ $endpoint }}" data-proof="{{ $proof }}"
        data-logo="{{ asset(ltrim(config('branding.logo'), '/')) }}"></div>
    <div class="enquiry-boot" role="status">
        <h1>Admin Enquiry Form</h1>
        <p id="enquiry-boot-message">Loading the enquiry form.</p>
        <noscript>Enable JavaScript and reload to use the enquiry form.</noscript>
        <p><a href="">Reload form</a></p>
    </div>
    <script>
        setTimeout(function () {
            var root = document.getElementById('admin-enquiry-form');
            if (!root.hasChildNodes()) {
                document.getElementById('enquiry-boot-message').textContent = 'The form could not start. Reload to try again.';
            }
        }, 10000);
    </script>
</body>
</html>
