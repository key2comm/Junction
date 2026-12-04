/**
 * A small Markdown renderer for AI answers. Safe by construction: all text is
 * HTML-escaped first, and only a fixed set of tags is produced (headings,
 * lists, paragraphs, bold, italics, inline code, code blocks, tables-as-text).
 * No links or images, so an answer can't inject HTML or load anything.
 */
const escape = (s: string) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');

function inline(text: string): string {
    return escape(text)
        .replace(/`([^`]+)`/g, '<code>$1</code>')
        .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
        .replace(/(^|[^*])\*([^*\s][^*]*)\*/g, '$1<em>$2</em>');
}

export function renderMarkdown(source: string): string {
    const lines = source.replace(/\r\n/g, '\n').split('\n');
    const html: string[] = [];
    let list: 'ul' | 'ol' | null = null;
    let paragraph: string[] = [];
    let code: string[] | null = null;

    const closeParagraph = () => {
        if (paragraph.length) html.push(`<p>${paragraph.map(inline).join('<br>')}</p>`);
        paragraph = [];
    };
    const closeList = () => {
        if (list) html.push(`</${list}>`);
        list = null;
    };

    for (const line of lines) {
        if (code !== null) {
            if (/^\s*```/.test(line)) {
                html.push(`<pre class="ss-ai-code"><code>${escape(code.join('\n'))}</code></pre>`);
                code = null;
            } else {
                code.push(line);
            }
            continue;
        }
        if (/^\s*```/.test(line)) {
            closeParagraph();
            closeList();
            code = [];
            continue;
        }
        const heading = line.match(/^(#{1,6})\s+(.*)$/);
        const bullet = line.match(/^\s*[-*•]\s+(.*)$/);
        const numbered = line.match(/^\s*\d+[.)]\s+(.*)$/);
        if (heading) {
            closeParagraph();
            closeList();
            const level = Math.min(6, heading[1].length + 2); // h3 and smaller: the page already has its headings
            html.push(`<h${level}>${inline(heading[2])}</h${level}>`);
        } else if (bullet || numbered) {
            closeParagraph();
            const kind = bullet ? 'ul' : 'ol';
            if (list !== kind) {
                closeList();
                html.push(`<${kind}>`);
                list = kind;
            }
            html.push(`<li>${inline((bullet ?? numbered)![1])}</li>`);
        } else if (line.trim() === '') {
            closeParagraph();
            closeList();
        } else {
            closeList();
            paragraph.push(line);
        }
    }
    if (code !== null) html.push(`<pre class="ss-ai-code"><code>${escape((code as string[]).join('\n'))}</code></pre>`);
    closeParagraph();
    closeList();

    return html.join('\n');
}
