"""对照源 DOCX 检查导入结构；不把合法纯文本当排版事故。"""
import zipfile
import re
from xml.etree import ElementTree as ET


def normalized_text(text):
    return re.sub(r'[\s\u200b\ufeff]+', '', text)


def source_styles(path):
    with zipfile.ZipFile(path) as archive:
        document = ET.fromstring(archive.read('word/document.xml'))
    name = lambda node: node.tag.rsplit('}', 1)[-1].split(':')[-1]
    nodes = list(document.iter())
    tables = [node for node in nodes if name(node) == 'tbl']
    images = sum(name(node) in ['blip', 'imagedata'] for node in nodes)
    empty_tables = sum(not any((name(child) == 't' and (child.text or '').strip())
                              or name(child) in ['blip', 'imagedata'] for child in table.iter()) for table in tables)
    headings = sum(name(node) == 'pStyle' and any('heading' in value.lower() or '标题' in value for value in node.attrib.values()) for node in nodes)
    text = lambda node: normalized_text(''.join(child.text or '' for child in node.iter() if name(child) == 't'))
    paragraphs = [value for node in nodes if name(node) == 'p' and (value := text(node))]
    content_tables = []
    for table in tables:
        cells = [text(cell) for row in table if name(row) == 'tr' for cell in row if name(cell) == 'tc']
        cells = [cell for cell in cells if cell]
        if len(cells) > 1:
            content_tables.append(cells)
    return {'imgs': images, 'tables': len(tables), 'empty_tables': empty_tables, 'headings': headings,
            'excerpt': text(document)[:48], 'paragraphs': paragraphs, 'content_tables': content_tables,
            'strong': sum(name(node) == 'b' and not any(value in ['0', 'false', 'off'] for value in node.attrib.values()) for node in nodes),
            'lists': sum(name(node) == 'numPr' for node in nodes)}


def content_difference(expected, actual):
    paragraphs = expected.get('paragraphs', [])
    cursor = 0
    body = actual.get('body_text', '')
    for index, paragraph in enumerate(paragraphs, 1):
        position = body.find(paragraph, cursor)
        if position < 0:
            return {'paragraph': index, 'source_chars': sum(map(len, paragraphs)),
                    'editor_chars': len(body), 'paragraph_chars': len(paragraph), 'matched_through': cursor}
        cursor = position + len(paragraph)
    return None


def style_issues(expected, actual, *, diagnostics=None):
    issues = []
    if expected.get('imgs', 0) > actual.get('imgs', 0):
        issues.append('import_images_missing')
    difference = content_difference(expected, actual)
    if difference:
        issues.append('import_content_missing')
        if diagnostics is not None:
            diagnostics.update(difference)
    actual_tables = list(actual.get('content_tables', []))
    for table in expected.get('content_tables', []):
        if table not in actual_tables:
            issues.append('import_tables_missing')
            break
        actual_tables.remove(table)
    if actual.get('empty_tables', 0) > max(2, expected.get('empty_tables', 0) + 1):
        issues.append('import_empty_tables')
    source_formatting = sum(expected.get(key, 0) for key in ['tables', 'headings', 'strong', 'lists'])
    rendered_formatting = sum(actual.get(key, 0) for key in ['h2', 'h2_bar', 'h3', 'tables', 'strong', 'lists', 'styled'])
    if source_formatting and not rendered_formatting:
        issues.append('import_styles_missing')
    return issues
