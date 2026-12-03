package Arcane::IMAPBatch;

use strict;
use warnings;
use bytes ();

use constant MAX_MESSAGES => 16;
use constant MAX_MESSAGE_BYTES => 512 * 1024;
use constant MAX_BATCH_BYTES => 4 * 1024 * 1024;

sub new {
    my ($sync, $uids) = @_;
    my ($source, $destination) = @{$sync}{qw(imap1 imap2)};
    return unless @$uids > 1 && $source->Uid && $source->Peek && $source->imap4rev1;
    return if $source->Debug || $destination->Debug
        || grep { $sync->{$_} } qw(dry dry1 delete1 delete2 useuid skipcrossduplicates checkmessageexists);
    return unless $destination->has_capability('MULTIAPPEND')
        && $destination->has_capability('LITERAL+')
        && $destination->has_capability('UIDPLUS');
    return bless { uids => $uids, next => 0, copied => {} }, __PACKAGE__;
}

sub copy {
    my ($self, $sync, $uid, $source_folder, $folder, $metadata, $cache_dir) = @_;
    my @single = ($sync, $uid, $source_folder, $folder, $metadata, $cache_dir);

    if (exists $self->{copied}{$uid}) {
        return delete $self->{copied}{$uid};
    }
    return main::copy_message(@single) if $self->{fallback};

    if (($self->{uids}[$self->{next}] // '') ne $uid) {
        $self->{fallback} = 1;
        return main::copy_message(@single);
    }

    my @group;
    my $estimated = 0;
    my $cursor = $self->{next};
    my $remaining = $sync->{exitwhenover}
        ? $sync->{exitwhenover} - $sync->{total_bytes_transferred}
        : MAX_BATCH_BYTES + 1;
    while ($cursor < @{$self->{uids}} && @group < MAX_MESSAGES) {
        my $candidate = $self->{uids}[$cursor];
        my $size = $metadata->{$candidate}{'RFC822.SIZE'} // 0;
        last unless $size =~ /\A[0-9]+\z/ && $size > 0 && $size <= MAX_MESSAGE_BYTES;
        last if $estimated + $size > MAX_BATCH_BYTES || $estimated + $size >= $remaining;
        push @group, $candidate;
        $estimated += $size;
        $cursor++;
    }
    if (@group < 2) {
        $self->{next}++;
        return main::copy_message(@single);
    }

    my $entries = prepare($sync, \@group, $source_folder, $folder, $metadata, $cache_dir);
    my $ids = $entries && append_batch($sync->{imap2}, $folder, $entries, $remaining);
    if (!$ids) {
        # A tagged NO/BAD is an atomic rejection. A missing reply stops the run inside append_batch.
        $self->{fallback} = 1;
        return main::copy_message(@single);
    }

    $self->{next} = $cursor;
    $sync->{arcane_batches}++;
    $sync->{arcane_batch_messages} += @$entries;
    for my $i (0 .. $#$entries) {
        my $entry = $entries->[$i];
        my $source_uid = $entry->[3];
        my $destination_uid = $ids->[$i];
        $self->{copied}{$source_uid} = main::append_message_on_host2(@$entry, $destination_uid);
        if ($sync->{syncflagsaftercopy}) {
            main::syncflagsaftercopy($sync, $source_folder, $source_uid, $entry->[7], $folder, $destination_uid);
        }
    }

    return delete $self->{copied}{$uid};
}

sub prepare {
    my ($sync, $uids, $source_folder, $folder, $metadata, $cache_dir) = @_;
    # Partial FETCH bounds the literal size when a provider underreports RFC822.SIZE.
    my $max = MAX_MESSAGE_BYTES + 1;
    my $rows = $sync->{imap1}->fetch_hash($uids, "BODY.PEEK[]<0.$max>");
    return unless $rows;
    my %bodies;
    for my $uid (@$uids) {
        my $body = $rows->{$uid}{'BODY[]<0>'};
        return unless defined $body && bytes::length($body) == $metadata->{$uid}{'RFC822.SIZE'};
        $bodies{$uid} = $body;
    }

    local $sync->{arcane_batch_bodies} = \%bodies;
    local $sync->{arcane_batch_prepare} = 1;
    local $sync->{nb_msg_skipped} = $sync->{nb_msg_skipped};
    local $sync->{total_bytes_skipped} = $sync->{total_bytes_skipped};
    local $sync->{h1_nb_msg_processed} = $sync->{h1_nb_msg_processed};
    my @entries;
    for my $uid (@$uids) {
        my $entry = main::copy_message($sync, $uid, $source_folder, $folder, $metadata, $cache_dir);
        # The normal path handles filtering and accounting if any message was skipped.
        return unless $entry;
        push @entries, $entry;
    }
    return \@entries;
}

sub append_batch {
    my ($destination, $folder, $entries, $remaining) = @_;
    my $quoted_folder = $destination->Quote($folder);
    return if !defined $quoted_folder || $quoted_folder =~ /[\r\n\x00]/;
    my $command = "APPEND $quoted_folder";
    my $total = 0;
    for my $entry (@$entries) {
        my ($body_ref, $flags, $date) = @$entry[1, 7, 8];
        $flags = $destination->_clean_flags($flags) if defined $flags && length $flags;
        $date = $destination->_clean_date($date) if defined $date && length $date;
        return if (defined $flags && $flags =~ /[\r\n\x00]/) || (defined $date && $date =~ /[\r\n\x00]/);
        my $body = $$body_ref;
        $body =~ s/\r?\n/\r\n/g;
        my $length = bytes::length($body);
        $total += $length;
        return if $total > MAX_BATCH_BYTES || $total >= $remaining;
        $command .= ' ' . join(' ', grep { defined $_ && length $_ } ($flags, $date, "{$length+}")) . "\r\n" . $body;
    }

    # Do not use the client's reconnect-and-retry wrapper for a write.
    my $ok = $destination->_imap_command_do({ addcrlf => 0 }, $command . "\r\n");
    my @results = $destination->Results;
    my $tag = $destination->Count;
    my $reply = @results > 1 ? $results[-1] : '';
    return if !$ok && $reply =~ /^\Q$tag\E (?:NO|BAD)\b/i;
    die "IMAP batch write could not be confirmed; run a fresh destination comparison before retrying.\n" unless $ok;

    # Without one confirmed UID per message, do not report success or resend.
    if ($reply =~ /^\Q$tag\E OK \[APPENDUID [0-9]+ ([0-9,:]+)\]/i) {
        my $ids = expand_uids($1, scalar @$entries);
        return $ids if $ids;
    }
    die "IMAP batch write returned incomplete destination UIDs; run a fresh destination comparison before retrying.\n";
}

sub expand_uids {
    my ($set, $expected) = @_;
    my @ids;
    for my $part (split /,/, $set, -1) {
        return unless $part =~ /\A([1-9][0-9]{0,9})(?::([1-9][0-9]{0,9}))?\z/;
        my ($first, $last) = ($1, $2 // $1);
        return if $last < $first || $last > 4294967295 || @ids + $last - $first + 1 > $expected;
        return if @ids && $first <= $ids[-1];
        push @ids, $first .. $last;
    }
    return @ids == $expected ? \@ids : undef;
}
