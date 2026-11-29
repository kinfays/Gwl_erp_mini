{{-- Shown when the month's collection lacks Prev Month Payment and Offset Payment (com_uploads.collection_partial). --}}
@if (! empty($partialCollection))
    <x-ui.alert tone="warning" role="status" class="dash-row">Collection for this month excludes prior-month and offset payments: the month was read before they were kept. Upload the month again to include them.</x-ui.alert>
@endif
