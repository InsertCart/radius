{{--
    The button that installs or updates a theme from the directory.

    $item     the directory listing
    $label    button text
    $busy     button text while the request runs
    $class    button classes
    $confirm  true when this replaces a theme that did not come from the
              directory: the owner is asked first, and the server refuses the
              request without the "replace" field
--}}
<form method="POST" action="{{ route('admin.themes.marketplace.install', $item->slug) }}"
      @if ($confirm) data-confirm="{{ $item->name }} was not installed from the theme directory. Updating replaces its whole folder with version {{ $item->version }}, and any changes made to its files will be lost. Continue?" @endif
      onsubmit="if (this.dataset.confirm && ! confirm(this.dataset.confirm)) return false; this.querySelector('button').disabled = true; this.querySelector('button').textContent = '{{ $busy }}';">
    @csrf
    @if ($confirm)
        <input type="hidden" name="replace" value="1">
    @endif
    <button class="{{ $class }}">{{ $label }}</button>
</form>
