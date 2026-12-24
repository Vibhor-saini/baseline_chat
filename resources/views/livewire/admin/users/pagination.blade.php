<div>
    @if ($paginator->hasPages())
        <nav class="adm-pages" aria-label="Pages">
            <span>Showing {{ $paginator->firstItem() }} to {{ $paginator->lastItem() }} of {{ $paginator->total() }}</span>
            <div>
                <button type="button" class="adm-page" wire:click="previousPage" @disabled($paginator->onFirstPage())>Previous</button>
                @foreach ($elements as $element)
                    @if (is_string($element)) <span class="adm-page">{{ $element }}</span> @endif
                    @if (is_array($element))
                        @foreach ($element as $page => $url)
                            @if ($page == $paginator->currentPage())
                                <span class="adm-page" aria-current="page" wire:key="page-{{ $page }}">{{ $page }}</span>
                            @else
                                <button type="button" class="adm-page" wire:click="gotoPage({{ $page }})" wire:key="page-{{ $page }}" aria-label="Page {{ $page }}">{{ $page }}</button>
                            @endif
                        @endforeach
                    @endif
                @endforeach
                <button type="button" class="adm-page" wire:click="nextPage" @disabled(! $paginator->hasMorePages())>Next</button>
            </div>
        </nav>
    @endif
</div>
