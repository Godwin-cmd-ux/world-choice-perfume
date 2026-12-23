@extends('layouts.public')

@section('title', 'World Choice Perfume — Authentic & Premium Fragrances')

@push('styles')
<style>
    .cat-slideshow img.cat-slide {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        object-fit: cover;
        opacity: 0;
        transform: scale(1.05);
        transition: opacity 0.9s ease, transform 2.5s linear;
        will-change: opacity;
    }
    .cat-slideshow img.cat-slide.cat-active {
        opacity: 1;
    }
    .group:hover .cat-slideshow img.cat-slide.cat-active {
        transform: scale(1.12);
    }
</style>
@endpush

@section('content')
<!-- Hero Section -->
<section class="hero-gradient relative min-h-[75vh] sm:min-h-screen flex items-center overflow-hidden">
    <!-- Background Pattern -->
    <div class="absolute inset-0 opacity-5">
        <div class="absolute inset-0" style="background-image: radial-gradient(circle at 25% 25%, #C8A02A 1px, transparent 1px); background-size: 50px 50px;"></div>
    </div>

    <!-- Floating Elements -->
    <div class="absolute top-20 right-20 w-72 h-72 bg-gold-500/5 rounded-full blur-3xl"></div>
    <div class="absolute bottom-20 left-20 w-96 h-96 bg-gold-500/3 rounded-full blur-3xl"></div>

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 relative z-10 pt-20">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-8 sm:gap-12 items-center">
            <div class="fade-in">
                <div class="inline-flex items-center gap-2 px-3 py-1.5 sm:px-4 sm:py-2 rounded-full bg-gold-500/10 border border-gold-500/20 mb-5 sm:mb-8">
                    <span class="w-2 h-2 rounded-full bg-gold-400 animate-pulse"></span>
                    <span class="text-xs font-medium text-gold-400 tracking-wider uppercase">Tanzania's #1 Fragrance Store</span>
                </div>

                <h1 class="font-display text-4xl sm:text-6xl lg:text-7xl font-bold leading-tight mb-4 sm:mb-6">
                    <span class="text-white">World Choice</span><br>
                    <span class="gold-text">Perfume</span>
                </h1>

                <div class="mb-3 sm:mb-4">
                    <p class="text-base sm:text-xl text-gold-400 font-display italic tracking-wide">"Be Smart, Nukia Kijanja"</p>
                </div>

                <p class="text-base sm:text-lg text-gray-400 mb-6 sm:mb-8 max-w-lg leading-relaxed">
                    From the world's most iconic perfume houses to niche artisanal scents — find your signature fragrance at World Choice Perfume. Be smart, choose the best.
                </p>

                <div class="flex flex-wrap gap-3 sm:gap-4 mb-8 sm:mb-12">
                    <a href="{{ route('customer.products.index') }}" class="inline-flex items-center gap-2 px-6 py-3.5 sm:px-8 sm:py-4 bg-gradient-to-r from-gold-500 to-gold-600 text-dark-900 font-semibold rounded-xl hover:from-gold-400 hover:to-gold-500 transition-all duration-300 shadow-lg shadow-gold-500/25">
                        <i class="fas fa-shopping-bag"></i> Shop Now
                    </a>
                    <a href="#about" class="inline-flex items-center gap-2 px-6 py-3.5 sm:px-8 sm:py-4 border border-gold-500/30 text-gold-400 font-semibold rounded-xl hover:bg-gold-500/10 transition-all duration-300">
                        <i class="fas fa-play-circle"></i> Our Story
                    </a>
                </div>

                <!-- Trust Badges -->
                <div class="flex flex-wrap gap-x-5 gap-y-3 sm:gap-8">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-full bg-gold-500/10 flex items-center justify-center">
                            <i class="fas fa-certificate text-gold-400 text-sm"></i>
                        </div>
                        <div>
                            <p class="text-xs sm:text-sm font-semibold text-white">100% Authentic</p>
                            <p class="text-[10px] sm:text-xs text-gray-500">Guaranteed genuine</p>
                        </div>
                    </div>
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-full bg-gold-500/10 flex items-center justify-center">
                            <i class="fas fa-truck text-gold-400 text-sm"></i>
                        </div>
                        <div>
                            <p class="text-xs sm:text-sm font-semibold text-white">Fast Delivery</p>
                            <p class="text-[10px] sm:text-xs text-gray-500">Across Tanzania</p>
                        </div>
                    </div>
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-full bg-gold-500/10 flex items-center justify-center">
                            <i class="fas fa-shield-alt text-gold-400 text-sm"></i>
                        </div>
                        <div>
                            <p class="text-xs sm:text-sm font-semibold text-white">Secure Shopping</p>
                            <p class="text-[10px] sm:text-xs text-gray-500">Safe & reliable</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Hero Visual: square logo sunk into the background behind a translucent blur -->
            <div class="hidden lg:flex justify-center items-center relative">
                <div class="relative w-[26rem] h-[26rem]">
                    <!-- Background logo (square, rounded, softly blurred, translucent) -->
                    <div class="absolute inset-0 overflow-hidden rounded-[3rem] shadow-[0_0_90px_rgba(212,175,55,0.12)]">
                        <img src="{{ asset('dark_logo.jpeg') }}" alt="World Choice Perfume" class="w-full h-full object-cover scale-110 blur-[2px] opacity-55">
                        <!-- Light wash so the mark reads through the water instead of vanishing -->
                        <div class="absolute inset-0 bg-dark-950/25 backdrop-blur-[3px]"></div>
                        <!-- Soft gold glow so the backdrop blends into the hero -->
                        <div class="absolute inset-0 bg-gradient-to-br from-gold-500/10 via-transparent to-dark-950/50"></div>
                        <!-- Vignette so the rounded edges melt into the deep water -->
                        <div class="absolute inset-0 rounded-[3rem] shadow-[inset_0_0_70px_rgba(8,16,30,0.45)]"></div>
                        <div class="absolute inset-0 rounded-[3rem] ring-1 ring-gold-500/20"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bottom fade into next section -->
    <div class="pointer-events-none absolute inset-x-0 bottom-0 h-48 bg-gradient-to-b from-transparent to-dark-950"></div>

    <!-- Scroll Indicator -->
    <div class="absolute bottom-8 left-1/2 -translate-x-1/2 animate-bounce">
        <a href="#categories" class="text-gold-400/60 hover:text-gold-400 transition">
            <i class="fas fa-chevron-down text-xl"></i>
        </a>
    </div>
</section>

<!-- Categories Section -->
<section id="categories" class="py-14 sm:py-20 bg-dark-950">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="text-center mb-10 sm:mb-16 scroll-hidden">
            <span class="text-xs font-semibold tracking-[0.3em] uppercase text-gold-400/60">Our Collection</span>
            <h2 class="font-display text-3xl sm:text-5xl font-bold mt-3 mb-3 sm:mb-4">
                <span class="text-white">Shop by </span><span class="gold-text">Category</span>
            </h2>
            <p class="text-gray-400 max-w-2xl mx-auto">From bold masculine scents to elegant feminine fragrances and everything in between.</p>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-2 lg:grid-cols-5 gap-3 sm:gap-6 scroll-hidden">
            <a href="{{ route('customer.products.index', ['sex_category' => 'male']) }}" class="group relative h-52 sm:h-80 rounded-2xl overflow-hidden bg-dark-800 border border-dark-600 card-hover">
                @if($categoryImages['male']->count())
                    <div class="cat-slideshow absolute inset-0">
                        @foreach($categoryImages['male'] as $imgUrl)
                            <img src="{{ $imgUrl }}" alt="Men's fragrance" loading="lazy" decoding="async" class="cat-slide">
                        @endforeach
                    </div>
                @endif
                <div class="absolute inset-0 bg-gradient-to-t from-dark-900 via-dark-900/60 to-transparent z-10"></div>
                <div class="absolute inset-0 bg-gradient-to-br from-blue-900/20 to-dark-800"></div>
                <div class="absolute bottom-0 left-0 right-0 p-4 sm:p-6 z-20">
                    <div class="w-9 h-9 sm:w-12 sm:h-12 rounded-xl bg-blue-500/10 flex items-center justify-center mb-3 sm:mb-4">
                            <i class="fas fa-mars text-blue-400 text-base sm:text-xl"></i>
                    </div>
                    <h3 class="font-display text-sm sm:text-xl font-bold text-white mb-1">Men's Fragrances</h3>
                    <p class="text-[11px] sm:text-sm text-gray-400">Bold, powerful, unforgettable</p>
                    <div class="mt-2 sm:mt-3 flex items-center gap-2 text-gold-400 text-xs sm:text-sm font-medium group-hover:gap-3 transition-all">
                        Explore <i class="fas fa-arrow-right text-xs"></i>
                    </div>
                </div>
            </a>

            <a href="{{ route('customer.products.index', ['sex_category' => 'female']) }}" class="group relative h-52 sm:h-80 rounded-2xl overflow-hidden bg-dark-800 border border-dark-600 card-hover">
                @if($categoryImages['female']->count())
                    <div class="cat-slideshow absolute inset-0">
                        @foreach($categoryImages['female'] as $imgUrl)
                            <img src="{{ $imgUrl }}" alt="Women's fragrance" loading="lazy" decoding="async" class="cat-slide">
                        @endforeach
                    </div>
                @endif
                <div class="absolute inset-0 bg-gradient-to-t from-dark-900 via-dark-900/60 to-transparent z-10"></div>
                <div class="absolute inset-0 bg-gradient-to-br from-pink-900/20 to-dark-800"></div>
                <div class="absolute bottom-0 left-0 right-0 p-4 sm:p-6 z-20">
                    <div class="w-9 h-9 sm:w-12 sm:h-12 rounded-xl bg-pink-500/10 flex items-center justify-center mb-3 sm:mb-4">
                            <i class="fas fa-venus text-pink-400 text-base sm:text-xl"></i>
                    </div>
                    <h3 class="font-display text-sm sm:text-xl font-bold text-white mb-1">Women's Fragrances</h3>
                    <p class="text-[11px] sm:text-sm text-gray-400">Elegant, seductive, timeless</p>
                    <div class="mt-2 sm:mt-3 flex items-center gap-2 text-gold-400 text-xs sm:text-sm font-medium group-hover:gap-3 transition-all">
                        Explore <i class="fas fa-arrow-right text-xs"></i>
                    </div>
                </div>
            </a>

            <a href="{{ route('customer.products.index', ['sex_category' => 'unisex']) }}" class="group relative h-52 sm:h-80 rounded-2xl overflow-hidden bg-dark-800 border border-dark-600 card-hover">
                @if($categoryImages['unisex']->count())
                    <div class="cat-slideshow absolute inset-0">
                        @foreach($categoryImages['unisex'] as $imgUrl)
                            <img src="{{ $imgUrl }}" alt="Unisex fragrance" loading="lazy" decoding="async" class="cat-slide">
                        @endforeach
                    </div>
                @endif
                <div class="absolute inset-0 bg-gradient-to-t from-dark-900 via-dark-900/60 to-transparent z-10"></div>
                <div class="absolute inset-0 bg-gradient-to-br from-purple-900/20 to-dark-800"></div>
                <div class="absolute bottom-0 left-0 right-0 p-4 sm:p-6 z-20">
                    <div class="w-9 h-9 sm:w-12 sm:h-12 rounded-xl bg-purple-500/10 flex items-center justify-center mb-3 sm:mb-4">
                            <i class="fas fa-venus-mars text-purple-400 text-base sm:text-xl"></i>
                    </div>
                    <h3 class="font-display text-sm sm:text-xl font-bold text-white mb-1">Unisex Fragrances</h3>
                    <p class="text-[11px] sm:text-sm text-gray-400">For everyone, by everyone</p>
                    <div class="mt-2 sm:mt-3 flex items-center gap-2 text-gold-400 text-xs sm:text-sm font-medium group-hover:gap-3 transition-all">
                        Explore <i class="fas fa-arrow-right text-xs"></i>
                    </div>
                </div>
            </a>

            <a href="{{ route('customer.products.index', ['sex_category' => 'accessories']) }}" class="group relative h-52 sm:h-80 rounded-2xl overflow-hidden bg-dark-800 border border-dark-600 card-hover">
                @if($categoryImages['accessories']->count())
                    <div class="cat-slideshow absolute inset-0">
                        @foreach($categoryImages['accessories'] as $imgUrl)
                            <img src="{{ $imgUrl }}" alt="Accessories" loading="lazy" decoding="async" class="cat-slide">
                        @endforeach
                    </div>
                @endif
                <div class="absolute inset-0 bg-gradient-to-t from-dark-900 via-dark-900/60 to-transparent z-10"></div>
                <div class="absolute inset-0 bg-gradient-to-br from-teal-900/20 to-dark-800"></div>
                <div class="absolute bottom-0 left-0 right-0 p-4 sm:p-6 z-20">
                    <div class="w-9 h-9 sm:w-12 sm:h-12 rounded-xl bg-teal-500/10 flex items-center justify-center mb-3 sm:mb-4">
                            <i class="fas fa-spray-can-sparkles text-teal-400 text-base sm:text-xl"></i>
                    </div>
                    <h3 class="font-display text-sm sm:text-xl font-bold text-white mb-1">Accessories</h3>
                    <p class="text-[11px] sm:text-sm text-gray-400">Bottles & more</p>
                    <div class="mt-2 sm:mt-3 flex items-center gap-2 text-gold-400 text-xs sm:text-sm font-medium group-hover:gap-3 transition-all">
                        Explore <i class="fas fa-arrow-right text-xs"></i>
                    </div>
                </div>
            </a>

            <a href="{{ route('customer.products.index', ['sex_category' => 'topwear']) }}" class="group relative h-52 sm:h-80 rounded-2xl overflow-hidden bg-dark-800 border border-dark-600 card-hover">
                @if(($categoryImages['topwear'] ?? collect())->count())
                    <div class="cat-slideshow absolute inset-0">
                        @foreach($categoryImages['topwear'] as $imgUrl)
                            <img src="{{ $imgUrl }}" alt="Topwear" loading="lazy" decoding="async" class="cat-slide">
                        @endforeach
                    </div>
                @endif
                <div class="absolute inset-0 bg-gradient-to-t from-dark-900 via-dark-900/60 to-transparent z-10"></div>
                <div class="absolute inset-0 bg-gradient-to-br from-amber-900/20 to-dark-800"></div>
                <div class="absolute bottom-0 left-0 right-0 p-4 sm:p-6 z-20">
                    <div class="w-9 h-9 sm:w-12 sm:h-12 rounded-xl bg-amber-500/10 flex items-center justify-center mb-3 sm:mb-4">
                            <i class="fas fa-tshirt text-amber-400 text-base sm:text-xl"></i>
                    </div>
                    <h3 class="font-display text-sm sm:text-xl font-bold text-white mb-1">Topwear</h3>
                    <p class="text-[11px] sm:text-sm text-gray-400">Style that speaks</p>
                    <div class="mt-2 sm:mt-3 flex items-center gap-2 text-gold-400 text-xs sm:text-sm font-medium group-hover:gap-3 transition-all">
                        Explore <i class="fas fa-arrow-right text-xs"></i>
                    </div>
                </div>
            </a>
        </div>
    </div>
</section>

<!-- Featured Brands -->
<section id="brands-home" class="py-14 sm:py-20 bg-dark-900/50">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="text-center mb-10 sm:mb-16 scroll-hidden">
            <span class="text-xs font-semibold tracking-[0.3em] uppercase text-gold-400/60">World-Class Houses</span>
            <h2 class="font-display text-3xl sm:text-5xl font-bold mt-3">
                <span class="text-white">Featured </span><span class="gold-text">Brands</span>
            </h2>
        </div>

        @if($featuredBrands->count() > 0)
            <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6 gap-3 sm:gap-6 scroll-hidden">
                @foreach($featuredBrands->take(12) as $brand)
                    <a href="{{ route('customer.products.index', ['brand' => $brand->name]) }}" class="group bg-dark-800/50 border border-dark-600 rounded-xl overflow-hidden hover:border-gold-500/30 hover:bg-dark-800 transition-all duration-300 text-center">
                        @if($brand->logo_url)
                            <div class="h-16 sm:h-24 w-full overflow-hidden bg-dark-700">
                                <img src="{{ $brand->logo_url }}" alt="{{ $brand->name }}" loading="lazy"
                                     class="w-full h-full object-cover group-hover:scale-105 transition-transform duration-500" style="object-position: center;">
                            </div>
                        @else
                            <div class="w-10 h-10 sm:w-14 sm:h-14 mx-auto rounded-full bg-dark-700 group-hover:bg-gold-500/10 flex items-center justify-center mt-4 sm:mt-6 transition-all">
                                <span class="font-display text-sm sm:text-lg font-bold text-gray-400 group-hover:text-gold-400 transition">{{ strtoupper(substr($brand->name, 0, 2)) }}</span>
                            </div>
                        @endif
                        <p class="text-xs sm:text-sm font-medium text-gray-300 group-hover:text-gold-400 transition py-3 sm:py-5">{{ $brand->name }}</p>
                    </a>
                @endforeach
            </div>

            <div class="text-center mt-8 sm:mt-12 scroll-hidden">
                <a href="{{ route('customer.brands') }}" class="inline-flex items-center gap-2 px-6 py-3 sm:px-8 sm:py-3.5 border border-gold-500/30 text-gold-400 font-semibold rounded-xl hover:bg-gold-500/10 transition-all duration-300">
                    View All Brands <i class="fas fa-arrow-right text-sm"></i>
                </a>
            </div>
        @else
            <div class="text-center py-12 scroll-hidden">
                <div class="w-16 h-16 rounded-full bg-dark-800 border border-dark-600 flex items-center justify-center mx-auto mb-3 sm:mb-4">
                    <i class="fas fa-crown text-gray-500 text-xl"></i>
                </div>
                <p class="text-gray-500">Brands are being added. Check back soon!</p>
            </div>
        @endif
    </div>
</section>

<!-- About Section -->
<section id="about" class="py-14 sm:py-20 bg-dark-950">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-8 sm:gap-16 items-center scroll-hidden">
            <div>
                <span class="text-xs font-semibold tracking-[0.3em] uppercase text-gold-400/60">Our Story</span>
                <h2 class="font-display text-3xl sm:text-5xl font-bold mt-3 mb-6">
                    <span class="text-white">Tanzania's Trusted</span><br>
                    <span class="gold-text">Fragrance House</span>
                </h2>
                <div class="space-y-3 sm:space-y-4 text-gray-400 leading-relaxed">
                    <p>
                        <strong class="gold-text">"Be Smart, Nukia Kijanja"</strong> — World Choice Perfume was founded with a singular vision: to bring the world's finest fragrances to Tanzania. What started as a passion for scent has grown into Tanzania's most trusted destination for authentic, premium perfumes.
                    </p>
                    <p>
                        Every bottle we carry is sourced directly from authorized distributors and manufacturers, ensuring you receive only genuine products.
                    </p>
                    <p>
                        With {{ $branches->count() }} branch{{ $branches->count() !== 1 ? 'es' : '' }} across Tanzania, we're always close to you. Our expert consultants are trained to help you find your perfect signature scent.
                    </p>
                </div>

                <div class="grid grid-cols-3 gap-3 sm:gap-6 mt-8 sm:mt-10">
                    <div class="text-center">
                        <p class="font-display text-2xl sm:text-3xl font-bold gold-text">200+</p>
                        <p class="text-xs text-gray-500 mt-1">Fragrances</p>
                    </div>
                    <div class="text-center">
                        <p class="font-display text-2xl sm:text-3xl font-bold gold-text">{{ $branches->count() }}</p>
                        <p class="text-xs text-gray-500 mt-1">Location{{ $branches->count() !== 1 ? 's' : '' }}</p>
                    </div>
                    <div class="text-center">
                        <p class="font-display text-2xl sm:text-3xl font-bold gold-text">10K+</p>
                        <p class="text-xs text-gray-500 mt-1">Happy Customers</p>
                    </div>
                </div>
            </div>

            <div class="relative">
                <div class="bg-gradient-to-br from-dark-800 to-dark-900 rounded-2xl border border-dark-600 p-5 sm:p-8">
                    <img src="{{ asset('our_logo.jpeg') }}" alt="World Choice Perfume" class="w-full h-48 sm:h-80 object-cover rounded-xl mb-4 sm:mb-6">
                    <div class="flex items-center gap-4">
                        <div class="flex -space-x-2">
                            @for($i = 0; $i < 3; $i++)
                                <div class="w-10 h-10 rounded-full bg-gold-500/20 border-2 border-dark-800 flex items-center justify-center">
                                    <i class="fas fa-user text-gold-400 text-xs"></i>
                                </div>
                            @endfor
                        </div>
                        <div>
                            <p class="text-xs sm:text-sm font-semibold text-white">Trusted by 10,000+ Customers</p>
                            <div class="flex items-center gap-1 mt-1">
                                @for($i = 0; $i < 5; $i++)
                                    <i class="fas fa-star text-gold-400 text-xs"></i>
                                @endfor
                                <span class="text-xs text-gray-400 ml-1">4.9/5</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Our Branches Section -->
<section id="branches" class="py-14 sm:py-20 bg-dark-900/50">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="text-center mb-10 sm:mb-16 scroll-hidden">
            <span class="text-xs font-semibold tracking-[0.3em] uppercase text-gold-400/60">Visit Us</span>
            <h2 class="font-display text-3xl sm:text-5xl font-bold mt-3 mb-3 sm:mb-4">
                <span class="text-white">Our </span><span class="gold-text">Branches</span>
            </h2>
            <p class="text-gray-400 max-w-2xl mx-auto">Find us across Tanzania. Walk into any of our branches and let our experts help you find your perfect scent.</p>
        </div>

        @if($branches->count() > 0)
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-6 scroll-hidden">
                @foreach($branches as $index => $branch)
                    <div class="group bg-dark-800 border border-dark-600 rounded-2xl overflow-hidden card-hover">
                        <div class="h-36 sm:h-48 bg-gradient-to-br from-dark-700 to-dark-800 flex items-center justify-center relative overflow-hidden">
                            <div class="absolute inset-0 bg-gradient-to-br from-gold-500/5 to-transparent"></div>
                            @if($branch->profile_picture)
                                <div class="absolute inset-0 z-0">
                                    <img src="{{ $branch->profile_picture }}" alt="{{ $branch->name }}" class="w-full h-full object-cover">
                                    <div class="absolute inset-0 bg-gradient-to-t from-dark-900/70 via-transparent to-transparent"></div>
                                </div>
                            @else
                                <div class="w-20 h-20 rounded-full bg-gold-500/10 border border-gold-500/20 flex items-center justify-center z-10">
                                    <i class="fas fa-store text-gold-400 text-2xl"></i>
                                </div>
                            @endif
                            <div class="absolute top-4 right-4">
                                <span class="w-2.5 h-2.5 rounded-full bg-emerald-400 animate-pulse"></span>
                            </div>
                        </div>
                        <div class="p-4 sm:p-6">
                            <h3 class="font-display text-base sm:text-lg font-bold text-white mb-2 group-hover:text-gold-400 transition">{{ $branch->name }}</h3>
                            <div class="flex items-start gap-2 text-gray-400 text-sm mb-3">
                                <i class="fas fa-map-marker-alt text-gold-500/60 mt-0.5"></i>
                                <span>{{ $branch->address ?? 'Location details coming soon' }}</span>
                            </div>
                            @if($branch->latitude && $branch->longitude)
                                <div class="flex items-center gap-3 mt-1">
                                    <a href="{{ route('customer.twende-dukani', $branch->id) }}" class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-gold-500/10 border border-gold-500/30 text-gold-400 text-xs font-semibold rounded-lg hover:bg-gold-500/20 transition">
                                        <i class="fas fa-walking"></i> Twende Dukani
                                    </a>
                                </div>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @else
            <div class="text-center py-12">
                <div class="w-16 h-16 rounded-full bg-dark-800 border border-dark-600 flex items-center justify-center mx-auto mb-3 sm:mb-4">
                    <i class="fas fa-store text-gray-500 text-xl"></i>
                </div>
                <p class="text-gray-500">Our branches are being set up. Stay tuned!</p>
            </div>
        @endif
    </div>
</section>

<!-- Customer Reviews -->
@if($remarks->count() > 0)
<section id="reviews" class="py-14 sm:py-20 bg-dark-950">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="text-center mb-10 sm:mb-16 scroll-hidden">
            <span class="text-xs font-semibold tracking-[0.3em] uppercase text-gold-400/60">What Our Customers Say</span>
            <h2 class="font-display text-3xl sm:text-5xl font-bold mt-3 mb-3 sm:mb-4">
                <span class="text-white">Customer </span><span class="gold-text">Reviews</span>
            </h2>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-6 scroll-hidden">
            @foreach($remarks as $remark)
                <div class="bg-dark-800 border border-dark-600 rounded-2xl p-4 sm:p-6 card-hover">
                    <div class="flex items-center gap-1 mb-3 sm:mb-4">
                        @for($i = 0; $i < 5; $i++)
                            <i class="fas fa-star text-gold-400 text-xs"></i>
                        @endfor
                    </div>
                    <p class="text-gray-300 mb-4 leading-relaxed">
"{{ $remark->message ?? $remark->subject ?? '' }}"
                    </p>
                    <p class="text-sm font-semibold text-gold-400">{{ $remark->email ?? 'A happy customer' }}</p>
                </div>
            @endforeach
        </div>
    </div>
</section>
@endif

<!-- CTA Section -->
<section class="py-14 sm:py-20 bg-gradient-to-r from-dark-900 via-dark-800 to-dark-900 border-y border-dark-700">
    <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 text-center scroll-hidden">
        <h2 class="font-display text-3xl sm:text-5xl font-bold mb-4 sm:mb-6">
            <span class="text-white">Find Your </span><span class="gold-text">Signature Scent</span>
        </h2>
        <p class="text-base sm:text-lg text-gray-400 mb-6 sm:mb-8 max-w-2xl mx-auto">
            Visit any of our branches across Tanzania or shop online. Our fragrance experts are ready to help you discover your perfect match.
        </p>
        <div class="flex flex-wrap justify-center gap-3 sm:gap-4">
            <a href="{{ route('customer.products.index') }}" class="inline-flex items-center gap-2 px-6 py-3.5 sm:px-8 sm:py-4 bg-gradient-to-r from-gold-500 to-gold-600 text-dark-900 font-semibold rounded-xl hover:from-gold-400 hover:to-gold-500 transition-all duration-300 shadow-lg shadow-gold-500/25">
                <i class="fas fa-shopping-bag"></i> Browse Collection
            </a>
            <a href="{{ route('customer.orders.track') }}" class="inline-flex items-center gap-2 px-6 py-3.5 sm:px-8 sm:py-4 border border-gold-500/30 text-gold-400 font-semibold rounded-xl hover:bg-gold-500/10 transition-all duration-300">
                <i class="fas fa-truck"></i> Track Your Order
            </a>
        </div>
    </div>
</section>

<!-- Contact Us Section -->
<section id="contact-us" class="py-14 sm:py-20 bg-dark-950">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-8 sm:gap-12">
            <!-- Info Side -->
            <div class="scroll-hidden">
                <span class="text-xs font-semibold tracking-[0.3em] uppercase text-gold-400/60">We're Here to Help</span>
                <h2 class="font-display text-3xl sm:text-5xl font-bold mt-3 mb-6">
                    <span class="text-white">Contact </span><span class="gold-text">Us</span>
                </h2>
                <p class="text-gray-400 mb-6 sm:mb-10 max-w-lg leading-relaxed">
                    Questions about an order, a fragrance, or anything else? Send us a message and our customer care team will get back to you as soon as possible.
                </p>

                <div class="space-y-4 sm:space-y-5">
                    <a href="tel:{{ config('contact.dial') }}" class="flex items-center gap-4 group w-fit">
                        <div class="w-10 h-10 sm:w-11 sm:h-11 rounded-xl bg-gold-500/10 border border-gold-500/20 flex items-center justify-center group-hover:bg-gold-500/20 group-hover:border-gold-500/40 transition-colors">
                            <i class="fas fa-phone text-gold-400"></i>
                        </div>
                        <div>
                            <p class="text-sm text-gray-500">Call us</p>
                            <p class="text-white font-medium group-hover:text-gold-400 transition-colors">{{ config('contact.phone') }}</p>
                        </div>
                    </a>
                    @if(config('contact.whatsapp_link'))
                    <a href="{{ config('contact.whatsapp_link') }}" target="_blank" rel="noopener" class="flex items-center gap-4 group w-fit">
                        <div class="w-10 h-10 sm:w-11 sm:h-11 rounded-xl bg-gold-500/10 border border-gold-500/20 flex items-center justify-center group-hover:bg-gold-500/20 group-hover:border-gold-500/40 transition-colors">
                            <i class="fab fa-whatsapp text-gold-400"></i>
                        </div>
                        <div>
                            <p class="text-sm text-gray-500">WhatsApp</p>
                            <p class="text-white font-medium group-hover:text-gold-400 transition-colors">{{ config('contact.whatsapp') }}</p>
                        </div>
                    </a>
                    @endif
                    <div class="flex items-center gap-4">
                        <div class="w-10 h-10 sm:w-11 sm:h-11 rounded-xl bg-gold-500/10 border border-gold-500/20 flex items-center justify-center">
                            <i class="fas fa-clock text-gold-400"></i>
                        </div>
                        <div>
                            <p class="text-sm text-gray-500">Working hours</p>
                            <p class="text-white font-medium">{{ config('contact.hours') }}</p>
                        </div>
                    </div>
                    <div class="flex items-center gap-4">
                        <div class="w-10 h-10 sm:w-11 sm:h-11 rounded-xl bg-gold-500/10 border border-gold-500/20 flex items-center justify-center">
                            <i class="fas fa-envelope text-gold-400"></i>
                        </div>
                        <div>
                            <p class="text-sm text-gray-500">Email us</p>
                            <a href="mailto:{{ config('info_mail.address') }}"
                               class="text-white font-medium hover:text-gold-400 transition-colors">{{ config('info_mail.address') }}</a>
                        </div>
                    </div>
                    <div class="flex items-center gap-4">
                        <div class="w-10 h-10 sm:w-11 sm:h-11 rounded-xl bg-gold-500/10 border border-gold-500/20 flex items-center justify-center">
                            <i class="fas fa-headset text-gold-400"></i>
                        </div>
                        <div>
                            <p class="text-sm text-gray-500">Customer care</p>
                            <p class="text-white font-medium">Use the form — replies go to your email</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Form Side -->
            <div class="scroll-hidden">
                <div class="bg-dark-800/50 border border-dark-600 rounded-2xl p-5 sm:p-8">
                    @if(session('success'))
                        <div class="bg-green-500/10 border border-green-500/30 text-green-400 px-4 py-3 rounded-xl mb-6 text-sm">
                            <i class="fas fa-check-circle mr-1"></i> {{ session('success') }}
                        </div>
                    @endif

                    @if($errors->any())
                        <div class="bg-red-500/10 border border-red-500/30 text-red-400 px-4 py-3 rounded-xl mb-6 text-sm">
                            <ul class="list-disc list-inside">
                                @foreach($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <form method="POST" action="{{ route('customer.contact.store') }}" class="space-y-4">
                        @csrf

                        <div class="bg-gold-500/10 border border-gold-500/30 rounded-xl px-4 py-3 text-xs text-gold-300 flex items-center gap-2">
                            <i class="fas fa-building"></i> Your message goes straight to our Head Quarters – Mikocheni customer care team.
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-300 mb-2">Email Address *</label>
                                <input type="email" name="email" value="{{ old('email') }}" required
                                    class="w-full px-4 py-3 bg-dark-700 border border-dark-600 rounded-xl text-white placeholder-gray-500 focus:border-gold-500/50 focus:ring-1 focus:ring-gold-500/30 transition outline-none"
                                    placeholder="you@example.com">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-300 mb-2">Phone Number *</label>
                                <input type="text" name="phone" value="{{ old('phone') }}" required
                                    class="w-full px-4 py-3 bg-dark-700 border border-dark-600 rounded-xl text-white placeholder-gray-500 focus:border-gold-500/50 focus:ring-1 focus:ring-gold-500/30 transition outline-none"
                                    placeholder="+255 7XX XXX XXX">
                            </div>
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-gray-300 mb-2">Heading *</label>
                            <input type="text" name="subject" value="{{ old('subject') }}" required
                                class="w-full px-4 py-3 bg-dark-700 border border-dark-600 rounded-xl text-white placeholder-gray-500 focus:border-gold-500/50 focus:ring-1 focus:ring-gold-500/30 transition outline-none"
                                placeholder="What is your message about?">
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-gray-300 mb-2">Message *</label>
                            <textarea name="message" rows="5" required
                                class="w-full px-4 py-3 bg-dark-700 border border-dark-600 rounded-xl text-white placeholder-gray-500 focus:border-gold-500/50 focus:ring-1 focus:ring-gold-500/30 transition outline-none resize-none"
                                placeholder="Type your message here...">{{ old('message') }}</textarea>
                        </div>

                        <button type="submit" class="w-full py-3.5 bg-gradient-to-r from-gold-500 to-gold-600 text-dark-900 font-semibold rounded-xl hover:from-gold-400 hover:to-gold-500 transition-all duration-300 shadow-lg shadow-gold-500/25">
                            <i class="fas fa-paper-plane mr-2"></i> Send Message
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</section>
@endsection

@push('scripts')
<script>
    // Scroll reveal animation
    const observer = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                entry.target.classList.add('scroll-visible');
            }
        });
    }, { threshold: 0.1 });

    document.querySelectorAll('.scroll-hidden').forEach(el => observer.observe(el));
</script>

<script>
    // Category card background slideshows — crossfade every product image,
    // one at a time, cycling forever.
    document.querySelectorAll('.cat-slideshow').forEach(function (box) {
        var imgs = Array.prototype.slice.call(box.querySelectorAll('img'));
        if (imgs.length < 2) {
            imgs[0] && imgs[0].classList.add('cat-active');
            return;
        }
        var idx = 0;
        imgs[idx].classList.add('cat-active');
        setInterval(function () {
            imgs[idx].classList.remove('cat-active');
            idx = (idx + 1) % imgs.length;
            imgs[idx].classList.add('cat-active');
        }, 4000);
    });
</script>
@endpush
