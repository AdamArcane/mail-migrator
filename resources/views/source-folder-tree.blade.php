<ul class="source-folder-tree" role="list" @isset($branchId) id="{{ $branchId }}" @endisset>
    @foreach ($nodes as $node)
        @php
            $nodePath = ($treePath ?? 'root').'-'.$loop->index;
            $childrenId = 'folder-children-'.$nodePath;
        @endphp
        <li data-folder-node>
            <div class="folder-row">
                @if ($node['children'] !== [])
                    <button class="folder-toggle" type="button" aria-expanded="true" aria-controls="{{ $childrenId }}" aria-label="Collapse {{ $node['label'] }} subfolders" data-folder-label="{{ $node['label'] }}"><span aria-hidden="true">▾</span></button>
                @else
                    <span class="folder-toggle-spacer" aria-hidden="true"></span>
                @endif
                @if ($node['name'] !== null)
                    <label>
                        <input type="checkbox" name="folders[]" value="{{ $node['name'] }}" @checked(is_array($selectedFolders) && in_array($node['name'], $selectedFolders, true))>
                        <span>{{ $node['label'] }}</span>
                    </label>
                @else
                    <label>
                        <input type="checkbox" data-folder-group @disabled($node['children'] === []) aria-label="Select {{ $node['label'] }} subfolders">
                        <span class="folder-group">{{ $node['label'] }}</span>
                    </label>
                @endif
            </div>
            @if ($node['children'] !== [])
                @include('source-folder-tree', ['nodes' => $node['children'], 'treePath' => $nodePath, 'branchId' => $childrenId])
            @endif
        </li>
    @endforeach
</ul>
