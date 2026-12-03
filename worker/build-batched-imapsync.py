#!/usr/bin/env python3
"""Build the app's IMAP batching variant from the checked-in imapsync source."""

import hashlib
import pathlib
import sys


UPSTREAM = 'd81180a612f69678d0fed5286ac4459559380df5fa5b5a8976e262a9066cb69d'
COPY = 'my $h2_msg = copy_message( $sync, $h1_msg, $h1_fold, $h2_fold, $h1_fir_ref, $cache_dir ) ;'


def replace(source, original, replacement, count=1):
    if source.count(original) != count:
        raise ValueError('Unexpected imapsync source layout.')
    return source.replace(original, replacement)


def build(upstream, overlay):
    source = upstream.read_bytes()
    if hashlib.sha256(source).hexdigest() != UPSTREAM:
        raise ValueError('Bundled imapsync checksum mismatch.')
    script = source.decode('utf-8')

    loop = '        MESS: foreach my $m_id (@h1_hash_keys_sorted_by_uid) {'
    script = replace(script, loop, '''        my $arcane_batch = Arcane::IMAPBatch::new($sync,
            [map { $h1_hash{$_}{m} } grep { !exists $h2_hash{$_} } @h1_hash_keys_sorted_by_uid]);
''' + loop)
    loop = '        foreach my $h1_msg ( sort { $a <=> $b } keys %h1_msgs_copy_by_uid )'
    script = replace(script, loop, '''        $arcane_batch = Arcane::IMAPBatch::new($sync, [sort { $a <=> $b } keys %h1_msgs_copy_by_uid]);
''' + loop)
    script = replace(script, COPY, '''my $h2_msg = $arcane_batch
                    ? $arcane_batch->copy($sync, $h1_msg, $h1_fold, $h2_fold, $h1_fir_ref, $cache_dir)
                    : copy_message( $sync, $h1_msg, $h1_fold, $h2_fold, $h1_fir_ref, $cache_dir ) ;''', 2)

    append = r'        my $new_id = append_message_on_host2( $mysync, \$string, $h1_fold, $h1_msg, $string_len, $h2_fold, $h1_size, $h1_flags, $h1_date, $cache_dir ) ;'
    script = replace(script, append, r'''        if ( $mysync->{arcane_batch_prepare} ) {
                return [$mysync, \$string, $h1_fold, $h1_msg, $string_len, $h2_fold, $h1_size, $h1_flags, $h1_date, $cache_dir] ;
        }
''' + append)
    fetch = 'my $string_ok = $mysync->{ imap1 }->message_to_file( $string_ref, $h1_msg ) ;'
    script = replace(script, fetch, '''my $string_ok ;
        if ( $mysync->{arcane_batch_bodies} ) {
                $$string_ref = $mysync->{arcane_batch_bodies}{$h1_msg} ;
                $string_ok = defined $$string_ref ;
        } else {
                ''' + fetch.removeprefix('my ') + '''
        }''')
    append_args = 'my( $mysync, $string_ref, $h1_fold, $h1_msg, $string_len, $h2_fold, $h1_size, $h1_flags, $h1_date, $cache_dir ) = @ARG ;'
    script = replace(script, append_args, append_args.replace('$cache_dir )', '$cache_dir, $confirmed_uid )'))
    write = '$new_id = $mysync->{ imap2 }->append_string('
    script = replace(script, write, '$new_id = $confirmed_uid // ' + write.split(' = ', 1)[1])
    end = r'myprint( "++++ End looping on each folder\n"  ) ;'
    script = replace(script, end, end + r'''
myprintf("IMAP batch summary: %d messages in %d batches\n",
    $sync->{arcane_batch_messages} // 0, $sync->{arcane_batches} // 0);
''')
    return script + '\n' + overlay.read_text()


if __name__ == '__main__':
    upstream, overlay, output = map(pathlib.Path, sys.argv[1:])
    output.write_text(build(upstream, overlay))
