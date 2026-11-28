<div>
    <x-ui.page-header title="Commercial overview" description="Sales, billing and collection of the month against target." />
    @include('livewire.commercial.partials.reach-notice')
    @if ($hasReach)
        <x-ui.empty-state icon="upload" title="No month has been uploaded yet." description="The regional office uploads the billing system's Detailed Billing Report every month." />
    @endif
</div>
