<?php

use App\Models\Category;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public bool $mobile = false;

    private const MAIN_COUNT = 5;

    #[Computed]
    public function categories(): array
    {
        return Category::query()
            ->orderBy('id')
            ->limit(30)
            ->get(['name', 'slug'])
            ->toArray();
    }

    #[Computed]
    public function mainCategories(): array
    {
        return array_slice($this->categories, 0, self::MAIN_COUNT);
    }

    #[Computed]
    public function moreCategories(): array
    {
        return array_slice($this->categories, self::MAIN_COUNT);
    }
};
?>

<div x-data="{ moreOpen: false }">
    <nav @class([
        'flex flex-col gap-1' => $mobile,
        'hidden lg:flex items-center gap-[25px]' => !$mobile,
        'text-sm font-semibold text-slate-600',
    ])>
        @foreach ($this->mainCategories as $category)
            <a href="{{ route('category.show', $category['slug']) }}" wire:key="nav-main-{{ $category['slug'] }}" @click="moreOpen = false"
                @class(['rounded-lg px-3 py-3 hover:text-ocean' => $mobile, 'hover:text-ocean' => !$mobile])>{{ $category['name'] }}</a>
        @endforeach

        @if ($this->moreCategories !== [])
            <div class="relative" @click.outside="moreOpen = false">
                <button type="button" @click="moreOpen = !moreOpen" :aria-expanded="moreOpen" class="flex items-center gap-1 rounded-lg hover:text-ocean" @class(['w-full px-3 py-3 justify-between' => $mobile])>
                    More
                    <x-lucide-chevron-down class="size-5 transition-transform" x-bind:class="moreOpen && 'rotate-180'"/>
                </button>

                <div x-cloak x-show="moreOpen" x-transition @class([
                    'flex flex-col gap-1 pl-4' => $mobile,
                    'absolute right-0 top-full z-50 mt-2 min-w-48 rounded-lg border border-slate-200 bg-white py-2 shadow-lg' => !$mobile,
                ])>
                    @foreach ($this->moreCategories as $category)
                        <a href="{{ route('category.show', $category['slug']) }}" wire:key="nav-more-{{ $category['slug'] }}" @click="moreOpen = false" class="block rounded-lg px-4 py-2 hover:bg-slate-50 hover:text-ocean">
                            {{ $category['name'] }}
                        </a>
                    @endforeach
                </div>
            </div>
        @endif
    </nav>
</div>