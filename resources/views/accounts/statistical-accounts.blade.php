<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Home', 'url' => route('dashboard')], ['label' => 'Health Accounts Engine'], ['label' => 'Statistical Accounts']]" />
    <div class="mt-7"><livewire:sha-account-workspace /></div>
</x-app-layout>
