package com.anthony.minichat.ui

import androidx.compose.foundation.background
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.VerticalDivider
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.LinkAnnotation
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.TextLinkStyles
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDecoration
import androidx.compose.ui.text.withLink
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp

/**
 * Rendu markdown maison (sans dépendance) : gras, italique, code inline, blocs
 * de code, titres #–###, listes à puces et numérotées, liens cliquables,
 * séparateurs et tableaux GFM (en-tête en gras sur fond surfaceVariant,
 * séparateurs fins, alignement par cellule, défilement horizontal si large).
 *
 * Le rendu est multi-composants : chaque bloc est un [Text] ou une grille de
 * tableau dans une [Column]. Tout le texte non balisé est ajouté littéralement
 * dans l'[AnnotatedString] : aucun balisage ou entité n'est interprété, donc
 * aucune injection possible.
 */
@Composable
fun MarkdownText(
    text: String,
    modifier: Modifier = Modifier,
    style: TextStyle = MaterialTheme.typography.bodyMedium,
) {
    val linkColor = MaterialTheme.colorScheme.primary
    val blocks = remember(text) { splitBlocks(text) }
    Column(modifier = modifier, verticalArrangement = Arrangement.spacedBy(4.dp)) {
        for (block in blocks) {
            when (block) {
                is TableBlock -> TableGrid(block, style, linkColor)
                is TextBlock -> Text(
                    text = markdownToAnnotatedString(block.content, linkColor),
                    modifier = Modifier.fillMaxWidth(),
                    style = style,
                )
            }
        }
    }
}

/** Convertit un document markdown en [AnnotatedString] avec styles et liens. */
fun markdownToAnnotatedString(source: String, linkColor: Color): AnnotatedString = buildAnnotatedString {
    val lines = source.replace("\r\n", "\n").split('\n')
    var index = 0
    var firstBlock = true
    while (index < lines.size) {
        val line = lines[index]
        val trimmed = line.trim()

        // Bloc de code ```: rendu monospace, contenu littéral.
        if (trimmed.startsWith("```")) {
            index++
            val code = StringBuilder()
            while (index < lines.size && !lines[index].trim().startsWith("```")) {
                if (code.isNotEmpty()) code.append('\n')
                code.append(lines[index])
                index++
            }
            index++ // saute le ``` fermant (ou s'arrête en fin de texte)
            if (!firstBlock) append("\n")
            appendMonospace(code.toString())
            firstBlock = false
            continue
        }

        if (trimmed.isEmpty()) {
            index++
            continue
        }

        if (!firstBlock) append("\n")
        firstBlock = false

        // Titres # à ###
        val heading = HEADING_REGEX.matchEntire(trimmed)
        if (heading != null) {
            appendStyled(heading.groupValues[2], headingStyle(heading.groupValues[1].length), linkColor)
            index++
            continue
        }

        // Séparateur horizontal
        if (SEPARATOR_REGEX.matchEntire(trimmed) != null) {
            append("────────────")
            index++
            continue
        }

        // Tableau GFM : repli monospace, uniquement pour les appels directs
        // (MarkdownText intercepte les tableaux avant et rend une vraie grille).
        if (trimmed.startsWith("|") || (trimmed.contains('|') && looksLikeTable(lines, index))) {
            while (index < lines.size && lines[index].contains('|')) {
                appendMonospace(lines[index].trim())
                index++
                if (index < lines.size && lines[index].contains('|')) append("\n")
            }
            continue
        }

        // Liste à puces
        val bullet = BULLET_REGEX.matchEntire(line)
        if (bullet != null) {
            append("•  ")
            appendStyled(bullet.groupValues[1], SpanStyle(), linkColor)
            index++
            continue
        }

        // Liste numérotée
        val ordered = ORDERED_REGEX.matchEntire(line)
        if (ordered != null) {
            append("${ordered.groupValues[1]}. ")
            appendStyled(ordered.groupValues[2], SpanStyle(), linkColor)
            index++
            continue
        }

        // Paragraphe : lignes consécutives fusionnées (retours à la ligne mous)
        val paragraph = StringBuilder(trimmed)
        index++
        while (index < lines.size) {
            val next = lines[index].trim()
            if (next.isEmpty() ||
                next.startsWith("```") ||
                next.startsWith("|") ||
                HEADING_REGEX.matchEntire(next) != null ||
                BULLET_REGEX.matchEntire(lines[index]) != null ||
                ORDERED_REGEX.matchEntire(lines[index]) != null ||
                SEPARATOR_REGEX.matchEntire(next) != null
            ) {
                break
            }
            paragraph.append(' ').append(next)
            index++
        }
        appendStyled(paragraph.toString(), SpanStyle(), linkColor)
    }
}

/** Bloc de rendu : texte markdown quelconque ou tableau GFM. */
private sealed interface Block

private data class TextBlock(val content: String) : Block

private data class TableBlock(
    val rows: List<List<String>>,
    val alignments: List<TextAlign>,
) : Block

/** Un tableau est reconnu dès que la ligne suivante est un séparateur |---|---|. */
private fun isTableStart(lines: List<String>, index: Int): Boolean {
    val trimmed = lines[index].trim()
    if (trimmed.startsWith("|")) return looksLikeTable(lines, index)
    return trimmed.contains('|') && looksLikeTable(lines, index)
}

/** Découpe le document en blocs texte et blocs tableau (tableaux extraits). */
private fun splitBlocks(source: String): List<Block> {
    val lines = source.replace("\r\n", "\n").split('\n')
    val blocks = mutableListOf<Block>()
    val current = StringBuilder()
    var index = 0

    fun flushText() {
        if (current.isNotBlank()) {
            blocks.add(TextBlock(current.toString()))
            current.clear()
        } else {
            current.clear()
        }
    }

    while (index < lines.size) {
        if (isTableStart(lines, index)) {
            flushText()
            val tableLines = mutableListOf<String>()
            while (index < lines.size && lines[index].contains('|') && lines[index].trim().isNotEmpty()) {
                tableLines.add(lines[index].trim())
                index++
            }
            parseTable(tableLines)?.let(blocks::add)
            continue
        }
        current.append(lines[index]).append('\n')
        index++
    }
    flushText()
    return blocks
}

/** Analyse les lignes d'un tableau GFM : en-tête, séparateur, corps. */
private fun parseTable(lines: List<String>): TableBlock? {
    if (lines.size < 2) return null
    val separator = TABLE_SEPARATOR_REGEX.matchEntire(lines[1]) ?: return null
    val alignments = splitTableRow(separator.value).map { cell ->
        val trimmed = cell.trim()
        val left = trimmed.startsWith(":")
        val right = trimmed.endsWith(":")
        when {
            left && right -> TextAlign.Center
            right -> TextAlign.Right
            else -> TextAlign.Left
        }
    }
    val rows = lines.filterIndexed { i, _ -> i != 1 }.map { splitTableRow(it) }
    if (rows.isEmpty()) return null
    return TableBlock(rows, alignments)
}

/** Découpe une ligne de tableau en cellules, en respectant les \| échappés. */
private fun splitTableRow(line: String): List<String> {
    val trimmed = line.trim().removePrefix("|").removeSuffix("|")
    val cells = mutableListOf<String>()
    val cell = StringBuilder()
    var escaped = false
    for (char in trimmed) {
        when {
            escaped -> {
                if (char != '|') cell.append('\\')
                cell.append(char)
                escaped = false
            }
            char == '\\' -> escaped = true
            char == '|' -> {
                cells.add(cell.toString())
                cell.clear()
            }
            else -> cell.append(char)
        }
    }
    if (escaped) cell.append('\\')
    cells.add(cell.toString())
    return cells
}

/** Grille de tableau : en-tête en gras sur fond surfaceVariant, séparateurs fins. */
@Composable
private fun TableGrid(table: TableBlock, style: TextStyle, linkColor: Color) {
    val dividerColor = MaterialTheme.colorScheme.outlineVariant
    val headerBackground = MaterialTheme.colorScheme.surfaceVariant
    Column(
        modifier = Modifier
            .fillMaxWidth()
            .horizontalScroll(rememberScrollState()),
    ) {
        // En-tête : gras, fond surfaceVariant, séparé du corps.
        Row {
            table.rows.first().forEachIndexed { column, cell ->
                Text(
                    text = inlineString(cell, SpanStyle(fontWeight = FontWeight.Bold), linkColor),
                    modifier = Modifier
                        .weight(1f, fill = false)
                        .background(headerBackground)
                        .padding(horizontal = 8.dp, vertical = 6.dp),
                    style = style,
                    textAlign = table.alignments.getOrElse(column) { TextAlign.Left },
                )
                if (column < table.rows.first().lastIndex) {
                    VerticalDivider(color = dividerColor)
                }
            }
        }
        HorizontalDivider(color = dividerColor)
        table.rows.drop(1).forEachIndexed { rowIndex, row ->
            Row {
                row.forEachIndexed { column, cell ->
                    Text(
                        text = inlineString(cell, SpanStyle(), linkColor),
                        modifier = Modifier
                            .weight(1f, fill = false)
                            .padding(horizontal = 8.dp, vertical = 6.dp),
                        style = style,
                        textAlign = table.alignments.getOrElse(column) { TextAlign.Left },
                    )
                    if (column < row.lastIndex) {
                        VerticalDivider(color = dividerColor)
                    }
                }
            }
            if (rowIndex < table.rows.lastIndex - 1) {
                HorizontalDivider(color = dividerColor)
            }
        }
    }
}

/** Construit l'[AnnotatedString] inline d'une cellule (code, liens, gras, italique). */
private fun inlineString(text: String, base: SpanStyle, linkColor: Color): AnnotatedString =
    buildAnnotatedString { appendStyled(text, base, linkColor) }

private fun looksLikeTable(lines: List<String>, index: Int): Boolean {
    val next = lines.getOrNull(index + 1)?.trim() ?: return false
    return TABLE_SEPARATOR_REGEX.matchEntire(next) != null
}

private fun AnnotatedString.Builder.appendMonospace(text: String) {
    val start = length
    append(text)
    if (length > start) {
        addStyle(SpanStyle(fontFamily = FontFamily.Monospace, fontSize = 13.sp), start, length)
    }
}

private fun AnnotatedString.Builder.appendStyled(text: String, base: SpanStyle, linkColor: Color) {
    for (segment in parseInline(text)) {
        when (segment) {
            is InlineLink -> withLink(
                LinkAnnotation.Url(
                    url = segment.url,
                    styles = TextLinkStyles(
                        style = SpanStyle(
                            color = linkColor,
                            textDecoration = TextDecoration.Underline,
                        ),
                    ),
                ),
            ) {
                append(segment.text)
            }
            is InlineText -> {
                val start = length
                append(segment.text)
                if (length > start) {
                    var span = base
                    if (segment.bold) span = span.copy(fontWeight = FontWeight.Bold)
                    if (segment.italic) span = span.copy(fontStyle = FontStyle.Italic)
                    if (segment.code) {
                        span = span.copy(fontFamily = FontFamily.Monospace, fontSize = 13.sp)
                    }
                    addStyle(span, start, length)
                }
            }
        }
    }
}

private fun headingStyle(level: Int): SpanStyle = when (level) {
    1 -> SpanStyle(fontWeight = FontWeight.Bold, fontSize = 20.sp)
    2 -> SpanStyle(fontWeight = FontWeight.Bold, fontSize = 17.sp)
    else -> SpanStyle(fontWeight = FontWeight.Bold, fontSize = 15.sp)
}

/** Segment inline : texte stylé ou lien. */
private sealed interface InlineSegment

private data class InlineText(
    val text: String,
    val bold: Boolean = false,
    val italic: Boolean = false,
    val code: Boolean = false,
) : InlineSegment

private data class InlineLink(val text: String, val url: String) : InlineSegment

private val HEADING_REGEX = Regex("^(#{1,3})\\s+(.*)$")
private val SEPARATOR_REGEX = Regex("^(-{3,}|\\*{3,})$")
private val BULLET_REGEX = Regex("^\\s*[-*+]\\s+(.*)$")
private val ORDERED_REGEX = Regex("^\\s*(\\d{1,3})[.)]\\s+(.*)$")
private val TABLE_SEPARATOR_REGEX = Regex("^\\|?(\\s*:?-{3,}:?\\s*\\|)+\\s*:?-{3,}:?\\s*\\|?$")
private val CODE_REGEX = Regex("`([^`\\n]+)`")
private val LINK_REGEX = Regex("\\[([^\\]]+)]\\(([^)\\s]+)\\)")
private val BOLD_REGEX = Regex("\\*\\*(.+?)\\*\\*")
private val ITALIC_REGEX = Regex("(?<!\\*)\\*([^*\\n]+)\\*(?!\\*)")

/** Range chevauchant un autre (bornes inclusives). */
private fun IntRange.intersects(other: IntRange): Boolean =
    first <= other.last && other.first <= last

/**
 * Analyse une ligne inline en segments : code, liens, gras, italique.
 * Le reste est du texte littéral (aucune interprétation supplémentaire).
 * En cas de chevauchement, le marqueur commençant le plus tôt gagne.
 */
private fun parseInline(text: String, bold: Boolean = false, italic: Boolean = false): List<InlineSegment> {
    data class Candidate(val priority: Int, val match: MatchResult)

    val candidates = buildList {
        CODE_REGEX.findAll(text).forEach { add(Candidate(0, it)) }
        LINK_REGEX.findAll(text).forEach { add(Candidate(1, it)) }
        BOLD_REGEX.findAll(text).forEach { add(Candidate(2, it)) }
        ITALIC_REGEX.findAll(text).forEach { add(Candidate(3, it)) }
    }
    val matches = candidates
        .filter { candidate ->
            candidates.none { other ->
                other.match !== candidate.match &&
                    other.match.range.first < candidate.match.range.first &&
                    other.match.range.intersects(candidate.match.range)
            }
        }
        .sortedBy { it.match.range.first }
    if (matches.isEmpty()) {
        return if (text.isEmpty()) emptyList() else listOf(InlineText(text, bold, italic))
    }
    val segments = mutableListOf<InlineSegment>()
    var cursor = 0
    for (candidate in matches) {
        val match = candidate.match
        if (match.range.first > cursor) {
            segments.add(InlineText(text.substring(cursor, match.range.first), bold, italic))
        }
        when {
            match.value.startsWith("`") ->
                segments.add(InlineText(match.groupValues[1], bold, italic, code = true))
            match.value.startsWith("[") ->
                segments.add(InlineLink(match.groupValues[1], match.groupValues[2]))
            match.value.startsWith("**") ->
                segments.addAll(parseInline(match.groupValues[1], bold = true, italic = italic))
            else ->
                segments.addAll(parseInline(match.groupValues[1], bold = bold, italic = true))
        }
        cursor = match.range.last + 1
    }
    if (cursor < text.length) {
        segments.add(InlineText(text.substring(cursor), bold, italic))
    }
    return segments
}
