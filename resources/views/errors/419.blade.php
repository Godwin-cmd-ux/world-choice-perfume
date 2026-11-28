<!DOCTYPE html>
{{-- Shown for Laravel's TokenMismatchException. The default "419 Page Expired"
     screen gives a member no way forward, so explain the common causes and
     offer a clean reload instead. --}}
<html lang="en" data-theme="dark">
<head>
    @include('partials.theme-boot')
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Session Expired — World Choice Perfume</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    @include('partials.theme-mode')
</head>
<body class="bg-gray-50 font-sans">
    <div class="min-h-screen flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-lg max-w-md w-full p-8 text-center">
            <div class="w-16 h-16 mx-auto mb-4 rounded-full bg-amber-100 flex items-center justify-center">
                <i class="fas fa-clock-rotate-left text-2xl text-amber-600"></i>
            </div>
            <h1 class="text-xl font-bold text-gray-800 mb-2">Session Expired</h1>
            <p class="text-sm text-gray-600 mb-1">{{ $message ?? 'Your session expired or this page is no longer current. Reload the page and try again.' }}</p>
            <p class="text-xs text-gray-400 mb-6">Nothing was saved. Reload first so the page gets a fresh security token, then submit your changes again.</p>
            <div class="flex items-center justify-center gap-3">
                @if(!empty($previousUrl))
                    <a href="{{ $previousUrl }}" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-lg text-white text-sm font-medium hover:opacity-90 transition" style="background-color: #F89A1E;">
                        <i class="fas fa-arrow-left"></i> Go back
                    </a>
                @endif
                <button onclick="window.location.reload()"
                        class="inline-flex items-center gap-2 px-5 py-2.5 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 text-sm font-medium transition">
                    <i class="fas fa-rotate-right"></i> Reload page
                </button>
            </div>
        </div>
    </div>
</body>
</html>
