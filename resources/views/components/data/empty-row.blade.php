@props(['colspan', 'title', 'description' => null, 'icon' => null])
<tr><td colspan="{{ $colspan }}" class="px-5 py-8"><x-ui.empty-state :title="$title" :description="$description" :icon="$icon" /></td></tr>
