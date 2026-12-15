package com.anthony.minichat.data

/**
 * Préréglage de génération du composeur, équivalent des trois cases du minichat web.
 *
 * [wire] est la valeur transmise sur le fil, [label] et [description] les libellés
 * français affichés, [mode] et [level] les paramètres effectifs envoyés au serveur.
 */
enum class Preset(
    val wire: String,
    val label: String,
    val description: String,
    val mode: Mode,
    val level: Level,
) {
    Local("local", "Local", "Priorité vie privée · plus lent", Mode.Local, Level.Local),
    Assistant("assistant", "Assistant", "Données réelles de la maison · peut créer des alertes", Mode.Local, Level.Assistant),
    Pro("pro", "Pro", "Mistral · payant", Mode.Pro, Level.Standard),
    ;

    companion object {
        /** Correspondances historiques du web (mode:niveau), tolérées en entrée. */
        private val LEGACY_ALIASES: Map<String, Preset> = mapOf(
            "local" to Local,
            "recherche" to Local,
            "reflexion" to Local,
            "investigation" to Local,
            "local:standard" to Local,
            "local:deep" to Local,
            "local:research" to Local,
            "local:assistant" to Assistant,
        )

        /**
         * Retrouve un préréglage depuis sa valeur fil (ou un alias historique) ;
         * toute valeur inconnue ou nulle retombe sur [Local].
         */
        fun fromWire(value: String?): Preset {
            val normalized = value?.trim()?.lowercase()
            if (normalized.isNullOrEmpty()) return Local
            return entries.firstOrNull { it.wire == normalized }
                ?: LEGACY_ALIASES[normalized]
                ?: Local
        }
    }
}
