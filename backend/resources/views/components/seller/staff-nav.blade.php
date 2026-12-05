@props(['canOrders' => false, 'canCatalog' => false, 'ordersRoute' => null])

{{-- Menu for store staff: only the pages their role in the selected store allows --}}
<nav class="space-y-1" data-test="seller-staff-nav">
    @if ($canOrders)
        <x-seller-sidebar-nav-item :route="$ordersRoute ?? route('seller.orders.index')" label="Orders" :active="request()->routeIs('seller.orders.*')">
            <x-slot:icon><flux:icon.clipboard-document-list class="size-5" /></x-slot:icon>
        </x-seller-sidebar-nav-item>
    @endif
    @if ($canCatalog)
        <x-seller-sidebar-nav-item :route="route('seller.products.index')" label="Products" :active="request()->routeIs('seller.products.index', 'seller.products.edit')">
            <x-slot:icon><flux:icon.cube class="size-5" /></x-slot:icon>
        </x-seller-sidebar-nav-item>
        <x-seller-sidebar-nav-item :route="route('seller.products.create')" label="Add Product" :active="request()->routeIs('seller.products.create')">
            <x-slot:icon><flux:icon.plus class="size-5" /></x-slot:icon>
        </x-seller-sidebar-nav-item>
    @endif
    <x-seller-sidebar-nav-item :route="route('seller.stores.choose')" label="Switch store" :active="request()->routeIs('seller.stores.choose')">
        <x-slot:icon><flux:icon.arrows-right-left class="size-5" /></x-slot:icon>
    </x-seller-sidebar-nav-item>
</nav>
