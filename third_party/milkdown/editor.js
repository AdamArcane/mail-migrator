import { CrepeBuilder } from '@milkdown/crepe/builder';
import { blockEdit } from '@milkdown/crepe/feature/block-edit';
import { linkTooltip } from '@milkdown/crepe/feature/link-tooltip';
import { listItem } from '@milkdown/crepe/feature/list-item';
import { placeholder } from '@milkdown/crepe/feature/placeholder';
import { table } from '@milkdown/crepe/feature/table';
import { toolbar } from '@milkdown/crepe/feature/toolbar';
import { editorViewCtx, editorViewOptionsCtx } from '@milkdown/kit/core';
import { uploadConfig } from '@milkdown/kit/plugin/upload';
import { replaceAll } from '@milkdown/kit/utils';

import '@milkdown/crepe/theme/common/prosemirror.css';
import '@milkdown/crepe/theme/common/reset.css';
import '@milkdown/crepe/theme/common/block-edit.css';
import '@milkdown/crepe/theme/common/link-tooltip.css';
import '@milkdown/crepe/theme/common/list-item.css';
import '@milkdown/crepe/theme/common/placeholder.css';
import '@milkdown/crepe/theme/common/table.css';
import '@milkdown/crepe/theme/common/toolbar.css';
import '@milkdown/crepe/theme/frame.css';

export async function createMarkdownEditor(root, textarea) {
    const crepe = new CrepeBuilder({ root })
        .addFeature(blockEdit)
        .addFeature(linkTooltip)
        .addFeature(listItem)
        .addFeature(placeholder, { text: textarea.placeholder, mode: 'doc' })
        .addFeature(table)
        .addFeature(toolbar);

    crepe.editor.config((ctx) => {
        ctx.update(editorViewOptionsCtx, (options) => ({
            ...options,
            attributes: {
                'aria-labelledby': textarea.labels[0].id,
                'aria-describedby': textarea.getAttribute('aria-describedby'),
                'aria-multiline': 'true',
                spellcheck: 'true',
            },
        }));
        // Pasted files would create blob URLs that only work during this page session.
        ctx.update(uploadConfig.key, (options) => ({ ...options, uploader: async () => [] }));
    });

    await crepe.create();

    return {
        setMarkdown: (markdown) => crepe.editor.action(replaceAll(markdown, true)),
        getMarkdown: crepe.getMarkdown,
        focus: () => crepe.editor.action((ctx) => ctx.get(editorViewCtx).focus()),
    };
}
