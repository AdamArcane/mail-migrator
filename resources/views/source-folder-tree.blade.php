<ul class="source-folder-tree" role="list" @isset($branchId) id="{{ $branchId }}" @endisset>
    @foreach ($nodes as $node)
        @php
            $nodePath = ($treePath ?? 'root').'-'.$loop->index;
            $childrenId = 'folder-children-'.$nodePath;
            $displayPath = [...($parentDisplayPath ?? []), $node['label']];
            $override = $node['name'] !== null ? ($overridesBySource[$node['name']] ?? null) : null;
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
            @if ($node['name'] !== null)
                <details class="folder-destination" data-folder-destination data-default-path="{{ implode('/', $displayPath) }}"
                    @if ($override) open @endif>
                    <summary><span data-folder-target>{{ $override['path'] ?? implode('/', $displayPath) }}</span> <span class="field-hint">· Edit destination</span>
                        <span class="field-error" data-folder-mapping-warning></span>
                    </summary>
                    <label for="folder-target-{{ $nodePath }}">Destination for {{ implode(' / ', $displayPath) }}</label>
                    <input id="folder-target-{{ $nodePath }}" type="text" maxlength="8192" data-folder-override disabled
                        value="{{ $override['path'] ?? '' }}" @if ($override['exact'] ?? false) data-exact-target="{{ $override['path'] }}" @endif>
                    @if ($override['exact'] ?? false)
                        <p class="field-hint">Saved exact path. Clear it or enter a new relative path before setting a root.</p>
                    @else
                        <p class="field-hint">Leave blank to keep the source path. Use / between levels.</p>
                    @endif
                </details>
            @endif
            @if ($node['children'] !== [])
                @include('source-folder-tree', ['nodes' => $node['children'], 'treePath' => $nodePath, 'branchId' => $childrenId, 'parentDisplayPath' => $displayPath])
            @endif
        </li>
    @endforeach
</ul>
