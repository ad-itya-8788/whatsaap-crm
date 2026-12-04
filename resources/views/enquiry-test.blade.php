{{-- Ye file Settings enquiry test form load karne wala Blade view ke liye hai. --}}<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>School Enquiry Form</title>
    @viteReactRefresh
    @vite('resources/js/enquiry-test.jsx')
</head>
<body>
    <div id="enquiry-test"></div>
</body>
</html>
