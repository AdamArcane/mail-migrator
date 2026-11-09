<ul class="source-folder-tree" role="list" @isset($branchId) id="{{ $branchId }}" @endisset>
    @foreach ($nodes as $node)
        @php
            $nodePath = ($treePath ?? 'root').'-'.$loop->index;
            $childrenId = 'folder-children-'.$nodePath;
            $displayPath = [...($parentDisplayPath ?? []), $node['label']];
            $defaultPath = implode('/', $displayPath);
            $selected = $node['name'] !== null && in_array($node['name'], $selectedFolders, true);
            $override = $node['name'] !== null ? ($overridesBySource[$node['name']] ?? null) : null;
            $exact = $override['exact'] ?? false;
            $target = $exact ? \App\Support\SourceFolders::displayName($override['path']) : ($override['path'] ?? $defaultPath);
            $root = is_string($destinationRoot ?? null) ? trim($destinationRoot) : '';
            if (! $exact && $root !== '') $target = $root.'/'.$target;
        @endphp
        <li data-folder-node data-folder-path="{{ $defaultPath }}">
            <div class="folder-row">
                @if ($node['children'] !== [])
                    <button class="folder-toggle" type="button" aria-expanded="true" aria-controls="{{ $childrenId }}" aria-label="Collapse {{ $node['label'] }} subfolders" data-folder-label="{{ $node['label'] }}"><span aria-hidden="true">▾</span></button>
                @else
                    <span class="folder-toggle-spacer" aria-hidden="true"></span>
                @endif
                @if ($node['name'] !== null)
                    <div class="folder-route">
                        <label>
                            <input type="checkbox" name="folders[]" value="{{ $node['name'] }}" @checked($selected)>
                            <span>{{ $node['label'] }}</span>
                        </label>
                        <span class="folder-route-target" data-folder-route @if (! $selected || $target === $defaultPath) hidden @endif>
                            <x-tabler-icon name="arrow-right" :size="14" />
                            <span class="visually-hidden">Destination:</span>
                            <span data-folder-target>{{ $target }}</span>
                        </span>
                    </div>
                    <button class="folder-map-button" type="button" data-folder-map-toggle aria-expanded="false"
                        aria-controls="folder-editor-{{ $nodePath }}" aria-label="Edit destination for {{ $defaultPath }}"
                        title="Edit destination" disabled @if (! $selected) hidden @endif>
                        <x-tabler-icon name="pencil" :size="16" />
                    </button>
                @else
                    <label>
                        <input type="checkbox" data-folder-group @disabled($node['children'] === []) aria-label="Select {{ $node['label'] }} subfolders">
                        <span class="folder-group">{{ $node['label'] }}</span>
                    </label>
                @endif
            </div>
            @if ($node['name'] !== null)
                <p class="folder-mapping-warning field-error" data-folder-mapping-warning hidden></p>
                <div class="folder-destination" id="folder-editor-{{ $nodePath }}" data-folder-destination data-default-path="{{ $defaultPath }}" hidden>
                    <label for="folder-target-{{ $nodePath }}">Destination path for {{ $node['label'] }}</label>
                    <input id="folder-target-{{ $nodePath }}" type="text" maxlength="8192" data-folder-override disabled
                        value="{{ $override['path'] ?? '' }}" placeholder="{{ $defaultPath }}"
                        @if ($exact) data-exact-target="{{ $override['path'] }}" data-exact-display="{{ \App\Support\SourceFolders::displayName($override['path']) }}" @endif>
                    <p class="field-hint">{{ $exact ? 'This saved path is exact. Clear it or enter a new path to make it relative to the root.' : 'Use / between levels. This path is relative to the destination root, if set.' }}</p>
                    <div class="folder-editor-actions">
                        <button class="button button-secondary" type="button" data-folder-map-reset>Use default</button>
                        <button class="button button-secondary" type="button" data-folder-map-done>Done</button>
                    </div>
                </div>
            @endif
            @if ($node['children'] !== [])
                @include('source-folder-tree', ['nodes' => $node['children'], 'treePath' => $nodePath, 'branchId' => $childrenId, 'parentDisplayPath' => $displayPath])
            @endif
        </li>
    @endforeach
</ul>
