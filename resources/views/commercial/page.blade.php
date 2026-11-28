{{-- The one wrapper of every Commercial screen: the ERP chrome around one Livewire component (docs/23-module-commercial.md). --}}
<x-erp-layout module="commercial" :title="$title">
    <div class="content">
        @livewire($screen, $params ?? [])
    </div>
</x-erp-layout>
