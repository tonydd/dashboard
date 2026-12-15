package com.anthony.minichat.ui

import androidx.annotation.DrawableRes
import com.anthony.minichat.R
import com.anthony.minichat.data.Preset

/**
 * Picto d'un préréglage dans le composeur : les tracés du sélecteur du minichat web,
 * teintés par l'appelant.
 */
@DrawableRes
fun Preset.iconRes(): Int = when (this) {
    Preset.Local -> R.drawable.ic_mode_standard
    Preset.Assistant -> R.drawable.ic_mode_assistant
    Preset.Pro -> R.drawable.ic_mode_pro
}
