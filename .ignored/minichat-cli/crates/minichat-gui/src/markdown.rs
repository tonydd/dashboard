//! Rendu markdown des réponses de l'assistant, aligné sur ce que le minichat web accepte
//! (`chatLogic.js` : titres `#`–`###`, listes, blocs de code, gras/italique/code, liens, tableaux
//! GFM, séparateurs). Le contenu est **toujours** rendu comme du texte : aucune balise n'est
//! interprétée, donc aucune injection n'est possible.
//!
//! Le découpage (fonction [`parse`]) est indépendant d'egui et testable. Les blocs hors tableau
//! sont fusionnés en une seule [`egui::text::LayoutJob`] (texte sélectionnable et copiable d'un
//! bloc) ; les tableaux GFM sont rendus à part, comme une grille egui ([`Block::Table`]).

use eframe::egui;
use egui::text::{LayoutJob, TextFormat};
use egui::{Align, FontId, Stroke, TextStyle};

/// Style d'un fragment de texte en ligne.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum SpanStyle {
    Normal,
    Bold,
    Italic,
    Code,
}

/// Fragment de texte en ligne et sa cible éventuelle.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Span {
    pub text: String,
    pub style: SpanStyle,
    pub link: Option<String>,
}

impl Span {
    fn new(text: impl Into<String>, style: SpanStyle) -> Self {
        Self {
            text: text.into(),
            style,
            link: None,
        }
    }
}

/// Alignement d'une colonne de tableau, déduit de la ligne de séparateur GFM.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Alignement {
    Gauche,
    Centre,
    Droite,
}

/// Bloc d'un message markdown.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Block {
    Paragraph(Vec<Span>),
    Heading { level: usize, spans: Vec<Span> },
    Bullet(Vec<Span>),
    Numbered { index: usize, spans: Vec<Span> },
    Code { lang: String, text: String },
    TableRow(Vec<Vec<Span>>),
    /// Tableau GFM complet : une ligne d'en-tête, les alignements par colonne et les lignes
    /// de corps. Constitué uniquement quand un séparateur `|:--|` suit une ligne de cellules ;
    /// sinon les lignes de cellules restent des [`Block::TableRow`].
    Table {
        header: Vec<Vec<Span>>,
        alignments: Vec<Alignement>,
        rows: Vec<Vec<Vec<Span>>>,
    },
    Rule,
}

/// Découpe un message markdown en blocs affichables.
pub fn parse(source: &str) -> Vec<Block> {
    let mut blocks = Vec::new();
    let mut paragraph: Vec<Span> = Vec::new();
    let mut code: Option<(String, String)> = None;

    let flush = |blocks: &mut Vec<Block>, paragraph: &mut Vec<Span>| {
        if !paragraph.is_empty() {
            blocks.push(Block::Paragraph(std::mem::take(paragraph)));
        }
    };

    for line in source.lines() {
        let trimmed = line.trim_end();
        if let Some((lang, mut buffer)) = code.take() {
            if trimmed.trim_start().starts_with("```") {
                blocks.push(Block::Code {
                    lang,
                    text: buffer.trim_end_matches('\n').to_string(),
                });
            } else {
                buffer.push_str(trimmed);
                buffer.push('\n');
                code = Some((lang, buffer));
            }
            continue;
        }
        if let Some(lang) = trimmed.trim_start().strip_prefix("```") {
            flush(&mut blocks, &mut paragraph);
            code = Some((lang.trim().to_string(), String::new()));
            continue;
        }
        if trimmed.trim().is_empty() {
            flush(&mut blocks, &mut paragraph);
            continue;
        }

        let indent_trimmed = trimmed.trim_start();
        if let Some((level, rest)) = heading(indent_trimmed) {
            flush(&mut blocks, &mut paragraph);
            blocks.push(Block::Heading {
                level,
                spans: inline(rest),
            });
            continue;
        }
        if is_rule(indent_trimmed) {
            flush(&mut blocks, &mut paragraph);
            blocks.push(Block::Rule);
            continue;
        }
        if is_table_separator(indent_trimmed) {
            // Un séparateur qui suit une ligne de cellules transforme celles-ci en en-tête de
            // tableau GFM ; sinon il est ignoré (comportement historique).
            let table = match blocks.last() {
                Some(Block::TableRow(header)) => {
                    let alignments = alignements_separateur(indent_trimmed, header.len());
                    Some(Block::Table {
                        header: header.clone(),
                        alignments,
                        rows: Vec::new(),
                    })
                }
                _ => None,
            };
            if let Some(table) = table {
                blocks.push(table);
            }
            continue;
        }
        if indent_trimmed.starts_with('|') && indent_trimmed.matches('|').count() >= 2 {
            flush(&mut blocks, &mut paragraph);
            let cells: Vec<Vec<Span>> = indent_trimmed
                .trim_matches('|')
                .split('|')
                .map(|cell| inline(cell.trim()))
                .collect();
            // Une ligne de cellules qui suit un tableau existant complète ses lignes de corps.
            if let Some(Block::Table { rows, .. }) = blocks.last_mut() {
                rows.push(cells);
            } else {
                blocks.push(Block::TableRow(cells));
            }
            continue;
        }
        if let Some(rest) = bullet(indent_trimmed) {
            flush(&mut blocks, &mut paragraph);
            blocks.push(Block::Bullet(inline(rest)));
            continue;
        }
        if let Some((index, rest)) = numbered(indent_trimmed) {
            flush(&mut blocks, &mut paragraph);
            blocks.push(Block::Numbered {
                index,
                spans: inline(rest),
            });
            continue;
        }

        if !paragraph.is_empty() {
            paragraph.push(Span::new(" ", SpanStyle::Normal));
        }
        paragraph.extend(inline(indent_trimmed));
    }

    if let Some((lang, buffer)) = code.take() {
        blocks.push(Block::Code {
            lang,
            text: buffer.trim_end_matches('\n').to_string(),
        });
    }
    flush(&mut blocks, &mut paragraph);
    blocks
}

/// Cibles de liens présentes dans le message, dans l'ordre d'apparition.
pub fn links(blocks: &[Block]) -> Vec<(String, String)> {
    let mut found: Vec<(String, String)> = Vec::new();
    let mut push = |span: &Span| {
        if let Some(url) = span.link.as_ref() {
            let target = (span.text.clone(), url.clone());
            if !found.contains(&target) {
                found.push(target);
            }
        }
    };
    for block in blocks {
        match block {
            Block::Paragraph(spans) | Block::Heading { spans, .. } | Block::Bullet(spans) => {
                spans.iter().for_each(&mut push)
            }
            Block::Numbered { spans, .. } => spans.iter().for_each(&mut push),
            Block::TableRow(cells) => cells.iter().flatten().for_each(&mut push),
            Block::Table { header, rows, .. } => {
                // header est une unique ligne d'en-tête (liste de cellules) ; rows liste les
                // lignes de corps. On parcourt ligne par ligne, cellule par cellule.
                std::iter::once(header)
                    .chain(rows.iter())
                    .for_each(|ligne| ligne.iter().flatten().for_each(&mut push))
            }
            Block::Code { .. } | Block::Rule => {}
        }
    }
    found
}

/// Souffle vertical (en points) entre le bloc précédent et le bloc courant : évite que titres,
/// listes et blocs de code se collent les uns aux autres dans le rendu.
fn espacement(precedent: Option<&Block>, courant: &Block) -> f32 {
    let est_titre = |block: &Block| matches!(block, Block::Heading { .. });
    let est_liste = |block: &Block| matches!(block, Block::Bullet(_) | Block::Numbered { .. });
    if let Some(precedent) = precedent {
        if est_liste(precedent) && est_liste(courant) {
            return 2.0;
        }
        if est_titre(precedent) {
            return 8.0;
        }
        if courant_est_espace_large(courant) {
            return 10.0;
        }
        if est_titre(courant) {
            return 14.0;
        }
        return 7.0;
    }
    7.0
}

/// Blocs dont l'entrée réclame un espacement plus ample (le saut avant un bloc de code, un
/// tableau, une ligne de tableau ou un séparateur horizontal).
fn courant_est_espace_large(courant: &Block) -> bool {
    matches!(
        courant,
        Block::Code { .. } | Block::TableRow(_) | Block::Table { .. } | Block::Rule
    )
}

/// Compose le message en un unique [`LayoutJob`], sélectionnable et copiable.
pub fn layout(blocks: &[Block], style: &egui::Style) -> LayoutJob {
    let body = TextStyle::Body.resolve(style);
    let small = TextStyle::Small.resolve(style);
    let mono = TextStyle::Monospace.resolve(style);
    let accent = style.visuals.hyperlink_color;
    let code_background = style.visuals.code_bg_color;
    let mut job = LayoutJob::default();
    job.wrap.max_width = f32::INFINITY;

    let push = |job: &mut LayoutJob, text: &str, format: TextFormat| {
        job.append(text, 0.0, format);
    };

    for (index, block) in blocks.iter().enumerate() {
        if index > 0 {
            // Le souffle entre deux blocs est une ligne vide dont la hauteur vaut l'espacement
            // choisi : epaint donne à un paragraphe vide la hauteur de ligne de la section qui le
            // précède, d'où deux sauts consécutifs — le premier porte la hauteur, le second ferme
            // la ligne vide.
            job.append(
                "\n",
                0.0,
                TextFormat {
                    line_height: Some(espacement(Some(&blocks[index - 1]), block)),
                    ..TextFormat::simple(body.clone(), style.visuals.text_color())
                },
            );
            job.append(
                "\n",
                0.0,
                TextFormat::simple(body.clone(), style.visuals.text_color()),
            );
        }
        match block {
            Block::Paragraph(spans) => {
                append_spans(&mut job, spans, body.clone(), mono.clone(), accent, style, None);
            }
            Block::Heading { level, spans: content } => {
                let size = match level {
                    1 => body.size * 1.45,
                    2 => body.size * 1.25,
                    _ => body.size * 1.10,
                };
                job.append(
                    "",
                    0.0,
                    TextFormat {
                        font_id: FontId::proportional(size),
                        color: style.visuals.strong_text_color(),
                        ..Default::default()
                    },
                );
                append_spans(
                    &mut job,
                    content,
                    FontId::proportional(size),
                    mono.clone(),
                    accent,
                    style,
                    None,
                );
            }
            Block::Bullet(content) => {
                push(&mut job, "•  ", TextFormat::simple(body.clone(), style.visuals.weak_text_color()));
                append_spans(&mut job, content, body.clone(), mono.clone(), accent, style, None);
            }
            Block::Numbered { index, spans: content } => {
                push(
                    &mut job,
                    &format!("{index}.  "),
                    TextFormat::simple(body.clone(), style.visuals.weak_text_color()),
                );
                append_spans(&mut job, content, body.clone(), mono.clone(), accent, style, None);
            }
            Block::Code { text, .. } => {
                for (line_index, line) in text.lines().enumerate() {
                    if line_index > 0 {
                        push(
                            &mut job,
                            "\n",
                            TextFormat::simple(body.clone(), style.visuals.text_color()),
                        );
                    }
                    push(
                        &mut job,
                        line,
                        TextFormat {
                            font_id: mono.clone(),
                            color: style.visuals.text_color(),
                            background: code_background,
                            ..Default::default()
                        },
                    );
                }
            }
            Block::TableRow(cells) => {
                let mut first = true;
                for cell in cells {
                    if !first {
                        push(&mut job, " │ ", TextFormat::simple(mono.clone(), style.visuals.weak_text_color()));
                    }
                    first = false;
                    append_spans(&mut job, cell, mono.clone(), mono.clone(), accent, style, None);
                }
            }
            Block::Table { header, rows, .. } => {
                // Version texte (layout()) : le rendu graphique en grille est assuré par
                // render()/render_table(). L'en-tête est mise en valeur par la couleur forte.
                for (index_ligne, ligne) in std::iter::once(header).chain(rows.iter()).enumerate() {
                    if index_ligne > 0 {
                        push(&mut job, "\n", TextFormat::simple(body.clone(), style.visuals.text_color()));
                    }
                    let couleur = (index_ligne == 0).then(|| style.visuals.strong_text_color());
                    let mut first = true;
                    for cell in ligne {
                        if !first {
                            push(&mut job, " │ ", TextFormat::simple(mono.clone(), style.visuals.weak_text_color()));
                        }
                        first = false;
                        append_spans(&mut job, cell, mono.clone(), mono.clone(), accent, style, couleur);
                    }
                }
            }
            Block::Rule => {
                push(
                    &mut job,
                    "—————",
                    TextFormat::simple(small.clone(), style.visuals.weak_text_color()),
                );
            }
        }
    }

    job
}

/// Affiche un message markdown : les blocs hors tableau dans un unique LayoutJob sélectionnable,
/// puis chaque tableau comme une grille egui dédiée, puis les liens du message.
pub fn render(ui: &mut egui::Ui, blocks: &[Block]) {
    if blocks.is_empty() {
        return;
    }
    // Les blocs hors tableau gardent le rendu texte fusionné (sélection/copie d'un bloc) ;
    // les tableaux sont interrompus pour devenir de vraies grilles egui.
    let mut run: Vec<Block> = Vec::new();
    for block in blocks {
        if let Block::Table { header, alignments, rows } = block {
            if !run.is_empty() {
                let job = layout(&run, ui.style());
                ui.add(egui::Label::new(job).wrap());
                run.clear();
            }
            // Souffle entre le texte précédent et le tableau.
            ui.add_space(4.0);
            render_table(ui, header, alignments, rows);
        } else {
            run.push(block.clone());
        }
    }
    if !run.is_empty() {
        let job = layout(&run, ui.style());
        ui.add(egui::Label::new(job).wrap());
    }
    let targets = links(blocks);
    if !targets.is_empty() {
        ui.add_space(2.0);
        ui.horizontal_wrapped(|ui| {
            ui.label(
                egui::RichText::new("Liens :")
                    .small()
                    .color(ui.visuals().weak_text_color()),
            );
            for (label, url) in targets {
                let caption = if label.trim().is_empty() || label == url {
                    url.clone()
                } else {
                    label
                };
                ui.hyperlink_to(egui::RichText::new(caption).small(), url);
            }
        });
    }
}

/// Rend un tableau GFM complet : grille egui avec en-tête sur fond léger, alignements par
/// colonne et retour à la ligne des cellules longues.
fn render_table(
    ui: &mut egui::Ui,
    header: &[Vec<Span>],
    alignments: &[Alignement],
    rows: &[Vec<Vec<Span>>],
) {
    let style = ui.style().clone();
    let body = TextStyle::Body.resolve(&style);
    let mono = TextStyle::Monospace.resolve(&style);
    let accent = style.visuals.hyperlink_color;
    // Le gras n'existe pas comme graisse de police dans egui (RichText::strong ne change que la
    // couleur) : l'en-tête est mise en valeur par la couleur forte sur un fond léger.
    let entete_couleur = style.visuals.strong_text_color();
    let entete_fond = style.visuals.faint_bg_color;

    egui::Frame::new()
        .stroke(style.visuals.widgets.noninteractive.bg_stroke)
        .inner_margin(egui::Margin::symmetric(6, 4))
        .show(ui, |ui| {
            egui::Grid::new(ui.id().with("tableau-markdown"))
                .striped(true)
                .spacing((12.0, 4.0))
                .show(ui, |ui| {
                    for (colonne, cellule) in header.iter().enumerate() {
                        ui.with_layout(
                            egui::Layout::top_down(alignement_egui(alignments.get(colonne))),
                            |ui| {
                                let mut job = LayoutJob::default();
                                job.wrap.max_width = f32::INFINITY;
                                append_spans(
                                    &mut job,
                                    cellule,
                                    body.clone(),
                                    mono.clone(),
                                    accent,
                                    &style,
                                    Some(entete_couleur),
                                );
                                // Fond léger derrière l'en-tête : egui::Label n'a pas de fond,
                                // on utilise un Frame englobant.
                                egui::Frame::new()
                                    .fill(entete_fond)
                                    .inner_margin(egui::Margin::symmetric(3, 1))
                                    .show(ui, |ui| {
                                        ui.add(egui::Label::new(job).wrap());
                                    });
                            },
                        );
                    }
                    ui.end_row();
                    for ligne in rows {
                        for (colonne, cellule) in ligne.iter().enumerate() {
                            ui.with_layout(
                                egui::Layout::top_down(alignement_egui(alignments.get(colonne))),
                                |ui| {
                                    let mut job = LayoutJob::default();
                                    job.wrap.max_width = f32::INFINITY;
                                    append_spans(
                                        &mut job,
                                        cellule,
                                        body.clone(),
                                        mono.clone(),
                                        accent,
                                        &style,
                                        None,
                                    );
                                    ui.add(egui::Label::new(job).wrap());
                                },
                            );
                        }
                        ui.end_row();
                    }
                });
        });
}

/// Traduit un alignement de colonne en alignement egui (croix horizontale, colonne remplie).
fn alignement_egui(alignement: Option<&Alignement>) -> Align {
    match alignement {
        Some(Alignement::Centre) => Align::Center,
        Some(Alignement::Droite) => Align::RIGHT,
        _ => Align::LEFT,
    }
}

/// Interprète une ligne de séparateur GFM (`|:--|:-:|--:|`) en alignements par colonne, à raison
/// d'une colonne par cellule ; les colonnes excédentaires ou manquantes reviennent à gauche.
fn alignements_separateur(line: &str, colonnes: usize) -> Vec<Alignement> {
    let mut alignements: Vec<Alignement> = line
        .trim_matches('|')
        .split('|')
        .map(|cellule| {
            let cellule = cellule.trim();
            match (cellule.starts_with(':'), cellule.ends_with(':') && cellule.len() > 1) {
                (true, true) => Alignement::Centre,
                (false, true) => Alignement::Droite,
                _ => Alignement::Gauche,
            }
        })
        .collect();
    while alignements.len() < colonnes {
        alignements.push(Alignement::Gauche);
    }
    alignements
}

fn append_spans(
    job: &mut LayoutJob,
    content: &[Span],
    body: FontId,
    mono: FontId,
    accent: egui::Color32,
    style: &egui::Style,
    // Couleur forcée (en-tête de tableau) ; les liens gardent leur couleur d'accent.
    force_color: Option<egui::Color32>,
) {
    for span in content {
        let mut format = match span.style {
            SpanStyle::Normal => TextFormat::simple(body.clone(), style.visuals.text_color()),
            SpanStyle::Bold => TextFormat {
                font_id: body.clone(),
                color: style.visuals.strong_text_color(),
                ..Default::default()
            },
            SpanStyle::Italic => TextFormat {
                font_id: body.clone(),
                color: style.visuals.text_color(),
                italics: true,
                ..Default::default()
            },
            SpanStyle::Code => TextFormat {
                font_id: mono.clone(),
                color: style.visuals.text_color(),
                background: style.visuals.code_bg_color,
                ..Default::default()
            },
        };
        if let Some(couleur) = force_color {
            format.color = couleur;
        }
        if span.link.is_some() {
            format.color = accent;
            format.underline = Stroke::new(1.0_f32, accent);
        }
        job.append(&span.text, 0.0, format);
    }
}

fn heading(line: &str) -> Option<(usize, &str)> {
    let level = line.chars().take_while(|c| *c == '#').count();
    if !(1..=3).contains(&level) {
        return None;
    }
    let rest = line[level..].strip_prefix(' ')?;
    Some((level, rest.trim_end_matches(['#', ' '])))
}

fn is_rule(line: &str) -> bool {
    let trimmed = line.trim();
    if trimmed.len() < 3 {
        return false;
    }
    let character = trimmed.chars().next().unwrap_or(' ');
    matches!(character, '-' | '*' | '_') && trimmed.chars().all(|c| c == character)
}

fn is_table_separator(line: &str) -> bool {
    line.starts_with('|')
        && line
            .chars()
            .all(|c| matches!(c, '|' | '-' | ':' | ' '))
        && line.contains('-')
}

fn bullet(line: &str) -> Option<&str> {
    for marker in ["- ", "* ", "+ "] {
        if let Some(rest) = line.strip_prefix(marker) {
            return Some(rest.trim_start());
        }
    }
    None
}

fn numbered(line: &str) -> Option<(usize, &str)> {
    let digits: String = line.chars().take_while(|c| c.is_ascii_digit()).collect();
    if digits.is_empty() {
        return None;
    }
    let rest = line[digits.len()..].strip_prefix(". ")?;
    let index = digits.parse::<usize>().ok()?;
    Some((index, rest.trim_start()))
}

/// Découpe une ligne en fragments stylés (gras, italique, code, liens markdown et URL nues).
fn inline(text: &str) -> Vec<Span> {
    let mut spans: Vec<Span> = Vec::new();
    let mut buffer = String::new();
    let chars: Vec<char> = text.chars().collect();
    let mut index = 0;

    let flush = |buffer: &mut String, spans: &mut Vec<Span>, style: SpanStyle| {
        if !buffer.is_empty() {
            spans.push(Span::new(std::mem::take(buffer), style));
        }
    };

    while index < chars.len() {
        let rest: String = chars[index..].iter().collect();

        if rest.starts_with('`') {
            if let Some(end) = rest[1..].find('`') {
                flush(&mut buffer, &mut spans, SpanStyle::Normal);
                let code: String = rest[1..1 + end].to_string();
                spans.push(Span::new(code, SpanStyle::Code));
                index += 1 + end + 1;
                continue;
            }
        }
        if rest.starts_with("**") || rest.starts_with("__") {
            let marker: String = rest.chars().take(2).collect();
            if let Some(end) = rest[2..].find(&marker) {
                flush(&mut buffer, &mut spans, SpanStyle::Normal);
                let bold: String = rest[2..2 + end].to_string();
                spans.push(Span::new(bold, SpanStyle::Bold));
                index += 2 + end + 2;
                continue;
            }
        }
        if rest.starts_with('*') || rest.starts_with('_') {
            let marker = &rest[..1];
            if let Some(end) = rest[1..].find(marker) {
                if end > 0 {
                    flush(&mut buffer, &mut spans, SpanStyle::Normal);
                    let italic: String = rest[1..1 + end].to_string();
                    spans.push(Span::new(italic, SpanStyle::Italic));
                    index += 1 + end + 1;
                    continue;
                }
            }
        }
        if rest.starts_with('[') {
            if let Some(close) = rest.find("](") {
                if let Some(end) = rest[close + 2..].find(')') {
                    flush(&mut buffer, &mut spans, SpanStyle::Normal);
                    let label: String = rest[1..close].to_string();
                    let url: String = rest[close + 2..close + 2 + end].to_string();
                    spans.push(Span {
                        text: label,
                        style: SpanStyle::Normal,
                        link: Some(url),
                    });
                    index += close + 2 + end + 1;
                    continue;
                }
            }
        }
        if rest.starts_with("http://") || rest.starts_with("https://") {
            let mut end = rest
                .find(|c: char| c.is_whitespace() || matches!(c, ')' | ']' | '>' | '"'))
                .unwrap_or(rest.len());
            // La ponctuation finale de la phrase n'appartient pas à l'adresse.
            while end > 0
                && matches!(
                    rest[..end].chars().next_back(),
                    Some('.' | ',' | ';' | ':' | '!' | '?')
                )
            {
                end -= 1;
            }
            if end <= "https://".len() {
                buffer.push(chars[index]);
                index += 1;
                continue;
            }
            flush(&mut buffer, &mut spans, SpanStyle::Normal);
            let url: String = rest[..end].to_string();
            spans.push(Span {
                text: url.clone(),
                style: SpanStyle::Normal,
                link: Some(url),
            });
            index += end;
            continue;
        }

        buffer.push(chars[index]);
        index += 1;
    }

    flush(&mut buffer, &mut spans, SpanStyle::Normal);
    spans
}

#[cfg(test)]
mod tests {
    use super::*;

    fn text_of(spans: &[Span]) -> String {
        spans.iter().map(|span| span.text.as_str()).collect()
    }

    #[test]
    fn blocs_de_base() {
        let blocks = parse("# Titre\n\nUn **gras** et du `code`.\n\n- item\n1. premier\n\n```rust\nfn x() {}\n```\n\n---");
        assert_eq!(blocks[0], Block::Heading { level: 1, spans: vec![Span::new("Titre", SpanStyle::Normal)] });
        match &blocks[1] {
            Block::Paragraph(spans) => {
                assert_eq!(text_of(spans), "Un gras et du code.");
                assert!(spans.iter().any(|span| span.style == SpanStyle::Bold));
                assert!(spans.iter().any(|span| span.style == SpanStyle::Code));
            }
            other => panic!("paragraphe attendu, obtenu {other:?}"),
        }
        assert_eq!(blocks[2], Block::Bullet(vec![Span::new("item", SpanStyle::Normal)]));
        match &blocks[3] {
            Block::Numbered { index, spans } => {
                assert_eq!(*index, 1);
                assert_eq!(text_of(spans), "premier");
            }
            other => panic!("liste numérotée attendue, obtenue {other:?}"),
        }
        match &blocks[4] {
            Block::Code { lang, text } => {
                assert_eq!(lang, "rust");
                assert_eq!(text, "fn x() {}");
            }
            other => panic!("bloc de code attendu, obtenu {other:?}"),
        }
        assert_eq!(blocks[5], Block::Rule);
    }

    #[test]
    fn liens_markdown_et_url_nues() {
        let blocks = parse("Voir [la doc](https://exemple.test/doc) et https://exemple.test/nu.");
        let targets = links(&blocks);
        assert!(targets.contains(&("la doc".to_string(), "https://exemple.test/doc".to_string())));
        assert!(targets.iter().any(|(_, url)| url == "https://exemple.test/nu"));
    }

    #[test]
    fn contenu_non_balise_reste_litteral() {
        let blocks = parse("<script>alert(1)</script>");
        match &blocks[0] {
            Block::Paragraph(spans) => assert_eq!(text_of(spans), "<script>alert(1)</script>"),
            other => panic!("paragraphe attendu, obtenu {other:?}"),
        }
    }

    #[test]
    fn tableau_gfm() {
        let blocks = parse("| a | b |\n|---|---|\n| 1 | 2 |");
        assert_eq!(blocks.len(), 2);
        match &blocks[0] {
            Block::TableRow(cells) => assert_eq!(text_of(&cells[0]), "a"),
            other => panic!("ligne d'en-tête attendue, obtenue {other:?}"),
        }
        match &blocks[1] {
            Block::Table { header, alignments, rows } => {
                // Deux colonnes, alignement gauche par défaut.
                assert_eq!(*alignments, vec![Alignement::Gauche, Alignement::Gauche]);
                assert_eq!(header.len(), 2);
                assert_eq!(rows.len(), 1);
            }
            other => panic!("tableau attendu, obtenu {other:?}"),
        }
    }

    #[test]
    fn tableau_alignements() {
        let blocks = parse("| a | b | c |\n|:--|:-:|--:|\n| 1 | 2 | 3 |");
        match &blocks[1] {
            Block::Table { alignments, rows, .. } => {
                // Gauche par défaut, centre et droite explicites.
                assert_eq!(*alignments, vec![Alignement::Gauche, Alignement::Centre, Alignement::Droite]);
                assert_eq!(rows.len(), 1);
            }
            other => panic!("tableau attendu, obtenu {other:?}"),
        }
    }

    #[test]
    fn pipes_sans_separateur_reste_table_row() {
        let blocks = parse("| a | b |\n| c | d |");
        assert_eq!(blocks.len(), 2);
        match &blocks[0] {
            Block::TableRow(cells) => assert_eq!(text_of(&cells[0]), "a"),
            other => panic!("ligne de tableau simple attendue, obtenue {other:?}"),
        }
        assert!(matches!(&blocks[1], Block::TableRow(_)));
    }

    #[test]
    fn espacement_entre_blocs() {
        let paragraphe = Block::Paragraph(vec![Span::new("texte", SpanStyle::Normal)]);
        let titre = Block::Heading { level: 1, spans: vec![Span::new("Titre", SpanStyle::Normal)] };
        let puce = Block::Bullet(vec![Span::new("item", SpanStyle::Normal)]);
        let code = Block::Code { lang: "rust".into(), text: "fn x() {}".into() };

        // Valeur par défaut au premier bloc.
        assert_eq!(espacement(None, &paragraphe), 7.0);
        // Paragraphe → paragraphe.
        assert_eq!(espacement(Some(&paragraphe), &paragraphe), 7.0);
        // Paragraphe → titre.
        assert_eq!(espacement(Some(&paragraphe), &titre), 14.0);
        // Titre → paragraphe.
        assert_eq!(espacement(Some(&titre), &paragraphe), 8.0);
        // Puce → puce.
        assert_eq!(espacement(Some(&puce), &puce), 2.0);
        // Paragraphe → code.
        assert_eq!(espacement(Some(&paragraphe), &code), 10.0);
    }
}
