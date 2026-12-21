<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark light">
    <meta name="robots" content="noindex,nofollow">
    @vite(['resources/css/app.css', 'resources/js/app.ts'])
    @inertiaHead
</head>
<body>
    @inertia
    @if($siteAssistantPublicId && !auth()->check())
        <script src="{{ rtrim(config('app.url'), '/') }}/widget/v1/assistant.js?v=20261222" data-assistant-id="{{ $siteAssistantPublicId }}" defer></script>
    @endif
</body>
</html>
