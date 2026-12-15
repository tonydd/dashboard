//! Jetons visuels de l'interface : couleurs sémantiques, espacements, rayons et application au
//! style egui.
//!
//! Les valeurs sont centralisées ici pour que les écrans n'écrivent jamais de couleur littérale :
//! une évolution du thème se fait dans ce seul fichier. Les noms suivent la sémantique de l'usage
//! (surface, texte, accent) et non la couleur elle-même.

use eframe::egui::{
    self, Color32, CornerRadius, FontFamily, FontId, Margin, Shadow, Stroke, TextStyle, Vec2,
};

// ---------------------------------------------------------------------------
// Couleurs
// ---------------------------------------------------------------------------

/// Fond de fenêtre.
pub const APP_BG: Color32 = Color32::from_rgb(0xF5, 0xF6, 0xFA);
/// Volets, bulles et composeur.
pub const SURFACE: Color32 = Color32::from_rgb(0xFF, 0xFF, 0xFF);
/// Contrôles secondaires et panneaux doux.
pub const SURFACE_SUBTLE: Color32 = Color32::from_rgb(0xF8, 0xF9, 0xFC);
/// Texte principal.
pub const TEXT_PRIMARY: Color32 = Color32::from_rgb(0x20, 0x24, 0x37);
/// Métadonnées et texte d'aide.
pub const TEXT_SECONDARY: Color32 = Color32::from_rgb(0x68, 0x71, 0x87);
/// Séparateurs et contours de contrôle.
pub const BORDER: Color32 = Color32::from_rgb(0xE5, 0xE7, 0xEF);
/// Actions principales et états sélectionnés.
pub const ACCENT: Color32 = Color32::from_rgb(0x4B, 0x46, 0xC8);
/// Remplissage doux d'un état sélectionné (navigation, bulle utilisateur).
pub const ACCENT_SOFT: Color32 = Color32::from_rgb(0xEC, 0xEB, 0xFF);
/// État sain confirmé.
pub const SUCCESS: Color32 = Color32::from_rgb(0x16, 0x84, 0x5F);
/// Actions destructrices et erreurs.
pub const DANGER: Color32 = Color32::from_rgb(0xC7, 0x46, 0x46);
/// Fond des blocs de code et des extraits techniques.
pub const CODE_BG: Color32 = Color32::from_rgb(0xEF, 0xF1, 0xF7);
/// Avertissement (attente, relance).
pub const WARNING: Color32 = Color32::from_rgb(0x9A, 0x6A, 0x00);

// ---------------------------------------------------------------------------
// Espacements et rayons
// ---------------------------------------------------------------------------

/// Échelle d'espacement de base (4 pt).
pub const SPACE_XS: f32 = 4.0;
pub const SPACE_S: f32 = 8.0;
pub const SPACE_M: f32 = 12.0;
pub const SPACE_L: f32 = 16.0;
pub const SPACE_XL: f32 = 24.0;
pub const SPACE_XXL: f32 = 32.0;

/// Rayon des contrôles (boutons, champs, lignes de liste).
pub const RADIUS_CONTROL: u8 = 10;
/// Rayon des grandes surfaces (bulles, composeur, cartes).
pub const RADIUS_SURFACE: u8 = 14;

/// Largeur maximale de lecture d'une réponse assistée.
pub const READING_WIDTH: f32 = 860.0;
/// Largeur maximale d'une bulle de message utilisateur.
pub const USER_BUBBLE_WIDTH: f32 = 560.0;

// ---------------------------------------------------------------------------
// Application au style egui
// ---------------------------------------------------------------------------

/// Applique les jetons au contexte : palette, typographie et métriques.
///
/// Idempotent, mais coûteux à chaque image : l'appelant l'invoque une seule fois par contexte.
pub fn apply(ctx: &egui::Context) {
    let mut style = (*ctx.style()).clone();
    style.visuals = visuals();
    style.spacing.item_spacing = Vec2::new(SPACE_S, SPACE_S);
    style.spacing.button_padding = Vec2::new(SPACE_M, SPACE_XS + 2.0);
    style.spacing.interact_size.y = 30.0;
    style.spacing.menu_margin = Margin::same(SPACE_S as i8);
    style.spacing.window_margin = Margin::same(SPACE_M as i8);
    style.text_styles = text_styles();
    ctx.set_style(style);
}

/// Palette sémantique du thème clair.
fn visuals() -> egui::Visuals {
    let mut visuals = egui::Visuals::light();
    visuals.dark_mode = false;
    visuals.panel_fill = APP_BG;
    visuals.window_fill = SURFACE;
    visuals.extreme_bg_color = SURFACE_SUBTLE;
    visuals.faint_bg_color = SURFACE_SUBTLE;
    visuals.code_bg_color = CODE_BG;
    visuals.text_edit_bg_color = Some(SURFACE);
    visuals.override_text_color = Some(TEXT_PRIMARY);
    visuals.weak_text_color = Some(TEXT_SECONDARY);
    visuals.hyperlink_color = ACCENT;
    visuals.warn_fg_color = WARNING;
    visuals.error_fg_color = DANGER;
    visuals.selection.bg_fill = tint(ACCENT, 40);
    visuals.selection.stroke = Stroke::new(1.0_f32, ACCENT);
    visuals.window_stroke = Stroke::new(1.0_f32, BORDER);
    visuals.window_corner_radius = CornerRadius::same(RADIUS_SURFACE);
    visuals.menu_corner_radius = CornerRadius::same(RADIUS_CONTROL);
    visuals.window_shadow = soft_shadow();
    visuals.popup_shadow = soft_shadow();
    visuals.button_frame = true;

    let radius = CornerRadius::same(RADIUS_CONTROL);
    visuals.widgets.noninteractive = egui::style::WidgetVisuals {
        bg_fill: SURFACE,
        weak_bg_fill: SURFACE,
        bg_stroke: Stroke::new(1.0_f32, BORDER),
        corner_radius: radius,
        fg_stroke: Stroke::new(1.0_f32, TEXT_PRIMARY),
        expansion: 0.0,
    };
    visuals.widgets.inactive = egui::style::WidgetVisuals {
        bg_fill: SURFACE_SUBTLE,
        weak_bg_fill: SURFACE_SUBTLE,
        bg_stroke: Stroke::new(1.0_f32, BORDER),
        corner_radius: radius,
        fg_stroke: Stroke::new(1.0_f32, TEXT_PRIMARY),
        expansion: 0.0,
    };
    visuals.widgets.hovered = egui::style::WidgetVisuals {
        bg_fill: ACCENT_SOFT,
        weak_bg_fill: ACCENT_SOFT,
        bg_stroke: Stroke::new(1.0_f32, ACCENT),
        corner_radius: radius,
        fg_stroke: Stroke::new(1.5_f32, TEXT_PRIMARY),
        expansion: 1.0,
    };
    visuals.widgets.active = egui::style::WidgetVisuals {
        bg_fill: ACCENT_SOFT,
        weak_bg_fill: ACCENT_SOFT,
        bg_stroke: Stroke::new(1.5_f32, ACCENT),
        corner_radius: radius,
        fg_stroke: Stroke::new(1.5_f32, TEXT_PRIMARY),
        expansion: 1.0,
    };
    visuals.widgets.open = visuals.widgets.active;
    visuals
}

/// Échelle typographique : une seule famille (celle du système), des tailles sobres.
fn text_styles() -> std::collections::BTreeMap<TextStyle, FontId> {
    let proportional = FontFamily::Proportional;
    let monospace = FontFamily::Monospace;
    [
        (TextStyle::Small, FontId::new(12.5, proportional.clone())),
        (TextStyle::Body, FontId::new(15.0, proportional.clone())),
        (TextStyle::Button, FontId::new(14.0, proportional.clone())),
        (TextStyle::Heading, FontId::new(20.0, proportional)),
        (TextStyle::Monospace, FontId::new(13.5, monospace)),
    ]
    .into_iter()
    .collect()
}

/// Ombre très discrète, réservée aux fenêtres et aux menus.
fn soft_shadow() -> Shadow {
    Shadow {
        offset: [0, 2],
        blur: 12,
        spread: 0,
        color: Color32::from_black_alpha(18),
    }
}

/// Variante translucide d'une couleur, pour les remplissages doux.
pub fn tint(color: Color32, alpha: u8) -> Color32 {
    Color32::from_rgba_unmultiplied(color.r(), color.g(), color.b(), alpha)
}

// ---------------------------------------------------------------------------
// Texte
// ---------------------------------------------------------------------------

/// Titre de conversation (20 pt, semi-gras).
pub fn title(text: impl Into<String>) -> egui::RichText {
    egui::RichText::new(text.into())
        .size(20.0)
        .strong()
        .color(TEXT_PRIMARY)
}

/// Métadonnée ou texte d'aide (12,5 pt, atténué).
pub fn muted(text: impl Into<String>) -> egui::RichText {
    egui::RichText::new(text.into())
        .size(12.5)
        .color(TEXT_SECONDARY)
}

/// Intitulé de section du volet (11,5 pt, atténué, capitales).
pub fn section_label(text: impl Into<String>) -> egui::RichText {
    egui::RichText::new(text.into().to_uppercase())
        .size(11.5)
        .strong()
        .color(TEXT_SECONDARY)
}

/// Titre de ligne de la liste des conversations (14 pt, medium).
pub fn item_title(text: impl Into<String>) -> egui::RichText {
    egui::RichText::new(text.into()).size(14.0).strong()
}

/// Pastille d'état : petit libellé coloré sur fond doux.
pub fn badge(ui: &mut egui::Ui, text: impl Into<String>, color: Color32) {
    egui::Frame::new()
        .fill(tint(color, 26))
        .corner_radius(CornerRadius::same(6))
        .inner_margin(Margin::symmetric(6, 1))
        .show(ui, |ui| {
            ui.label(egui::RichText::new(text.into()).size(11.5).color(color));
        });
}

// ---------------------------------------------------------------------------
// Surfaces
// ---------------------------------------------------------------------------

/// Carte de surface : fond blanc, contour discret, rayon de grande surface.
pub fn card() -> egui::Frame {
    egui::Frame::new()
        .fill(SURFACE)
        .stroke(Stroke::new(1.0_f32, BORDER))
        .corner_radius(CornerRadius::same(RADIUS_SURFACE))
        .inner_margin(Margin::same(SPACE_M as i8))
        .outer_margin(Margin::symmetric(0, SPACE_XS as i8))
}

/// Contour de séparation horizontal, plus doux qu'un `ui.separator()`.
pub fn hairline(ui: &mut egui::Ui) {
    let width = ui.available_width();
    let (rect, _) = ui.allocate_exact_size(Vec2::new(width, 1.0), egui::Sense::hover());
    ui.painter().rect_filled(rect, 0.0, BORDER);
    ui.add_space(SPACE_XS);
}

/// Bouton d'action principale : plein accent, texte clair, largeur maîtrisée.
pub fn primary_button(text: impl Into<String>) -> egui::Button<'static> {
    egui::Button::new(egui::RichText::new(text.into()).color(SURFACE).strong())
        .fill(ACCENT)
        .corner_radius(CornerRadius::same(RADIUS_CONTROL))
        .min_size(Vec2::new(0.0, 34.0))
}
