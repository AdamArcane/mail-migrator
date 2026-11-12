<div>
    @if (isset($mailbox->display_name))
        <h3>{{ $mailbox->display_name }}</h3>
    @endif
    <p><strong>{{ $mailbox->login }}</strong> · {{ $mailbox->host }} · {{ $mailbox->provider === 'imap' ? strtoupper($mailbox->security) : $mailbox->label }}</p>
    <form method="post" action="{{ route('operator.destinations.delete', ['id' => $mailbox->id], false) }}">
        @csrf
        <p>This removes the saved entry from the source and destination pickers. In-progress transfers can continue.</p>
        <div class="form-actions">
            @if ($inModal)
                <button class="button-secondary" type="button" data-modal-close>Cancel</button>
            @else
                <a class="button button-secondary" href="{{ route('operator.destinations', absolute: false) }}">Cancel</a>
            @endif
            <button class="button-danger" type="submit">Delete mailbox</button>
        </div>
    </form>
</div>
