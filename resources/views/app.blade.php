<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Meridian</title>
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/js/main.ts'])
    @endif
</head>
<body>
    {{-- 规划包的线性图标，页面用 <svg><use href="#i-名称"/></svg> 引用 --}}
    {!! file_get_contents(resource_path('svg/icons.svg')) !!}
    <div id="app">
        @unless (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
            <p style="font-family: sans-serif; padding: 24px">前端页面尚未构建：开发时运行 <code>npm run dev</code>，部署包里已包含构建好的页面。</p>
        @endunless
    </div>
    <div id="overlay-root"></div>
</body>
</html>
