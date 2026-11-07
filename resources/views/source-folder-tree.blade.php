<ul class="source-folder-tree" role="list">
    @foreach ($nodes as $node)
        <li>
            @if ($node['name'] !== null)
                <label>
                    <input type="checkbox" name="folders[]" value="{{ $node['name'] }}" @checked(is_array($selectedFolders) && in_array($node['name'], $selectedFolders, true))>
                    <span>{{ $node['label'] }}</span>
                </label>
            @else
                <span class="folder-group">{{ $node['label'] }}</span>
            @endif
            @if ($node['children'] !== [])
                @include('source-folder-tree', ['nodes' => $node['children']])
            @endif
        </li>
    @endforeach
</ul>
