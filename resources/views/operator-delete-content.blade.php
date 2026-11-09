<div class="operator-delete-content">
    <h3>{{ $job->name ?: 'Unnamed migration' }}</h3>
    <p>Deleting this migration permanently removes its record, attempt history and connection checks. Its copied messages remain in the destination mailbox.</p>
    <p>Type <strong>DELETE</strong> to confirm. This action cannot be undone.</p>
    <form method="post" action="{{ route('operator.delete', ['id' => $job->id], false) }}">
        @csrf
        <label for="delete-confirmation">Confirmation</label>
        <input id="delete-confirmation" name="confirmation" required autocomplete="off" pattern="DELETE" value="{{ old('confirmation') }}">
        @error('confirmation')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        <div class="form-actions">
            <button class="button-danger" type="submit">Permanently delete migration</button>
            @if ($inModal ?? false)
                <button class="button button-secondary" type="button" data-modal-close>Keep migration</button>
            @else
                <a class="button button-secondary" href="{{ $job->archived_at ? route('operator.archived', absolute: false) : route('operator.index', absolute: false) }}">Keep migration</a>
            @endif
        </div>
    </form>
</div>
