# Suchbegriffe für Ausbildungsgesuche

Canonical Ausbildung taxonomy for Joinera matching and intake search.

- **Ausbildungsweg (industry)** — one of 8 training paths. Admin UI filter only; not stored.
- **Schwerpunkt (focus)** — workplace specialization Staff selects. Stored in `profile.industry[]`.
- **Suchbegriffe** — DE search synonyms for intake/crawl only; **not** shown as selectable chips.
- **match_key** — synonym family for hard match (`IndustryTaxonomy::familyKey`).

Hard match: specialization slugs, human Schwerpunkt labels, and Suchbegriffe in the same family match each other. Listing **category** free-text is detected the same way as titles (`detectFamilyInText`), so board strings like `Koch/Köchin` stay on-path.

---

## Pflegefachkraft (`pflegefachkraft`)

- **Schwerpunkte:** Krankenhaus · Altenpflege · Ambulante Pflege  
  (`krankenhaus`, `altenpflege`, `ambulante_pflege` · also `ambulante pflege`)
- **Suchbegriffe:** Pflegefachmann; Pflegefachfrau; Pflegefachkraft; Pflegefachmann/Pflegefachfrau; Gesundheits- und Krankenpfleger; Gesundheits- und Krankenpflegerin; Krankenpfleger; Krankenschwester; Altenpfleger; Altenpflegerin

## Pflegeassistenz (`pflegeassistent`)

- **Schwerpunkte:** Krankenhaus · Altenpflege · Ambulante Pflege  
  (`assistenz_krankenhaus`, `assistenz_altenpflege`, `assistenz_ambulant`)
- **Suchbegriffe:** Pflegeassistent; Pflegeassistentin; Pflegefachassistent; Pflegefachassistentin; Pflegefachhelfer; Krankenpflegehelfer; Krankenpflegehelferin; Gesundheits- und Krankenpflegehelfer; Altenpflegehelfer; Altenpflegehelferin

## Pflegehilfe (`pflegehelfer`)

- **Schwerpunkte:** Krankenhaus · Altenpflege · Ambulante Pflege  
  (`hilfe_krankenhaus`, `hilfe_altenpflege`, `hilfe_ambulant`)
- **Suchbegriffe:** Pflegehelfer; Pflegehelferin; Pflegehilfskraft; Pflegehilfe; Betreuungskraft; Altenbetreuung; Krankenbetreuung

## MFA (`mfa`)

- **Schwerpunkte:** Hausarztpraxis · Facharztpraxis · Klinik / MVZ  
  (`hausarztpraxis`, `facharztpraxis`, `klinik_mvz` · also `klinik`, `mvz`, `klinik / mvz`)
- **Suchbegriffe:** MFA; Medizinischer Fachangestellter; Medizinische Fachangestellte; Medizinische/r Fachangestellte/r; Arzthelfer; Arzthelferin

## ZFA (`zfa`)

- **Schwerpunkte:** Zahnarztpraxis · Kieferorthopädie · Oralchirurgie  
  (`zahnarztpraxis`, `kieferorthopaedie` / `kieferorthopädie`, `oralchirurgie`)
- **Suchbegriffe:** ZFA; Zahnmedizinischer Fachangestellter; Zahnmedizinische Fachangestellte; Zahnmedizinische/r Fachangestellte/r; Zahnarzthelfer; Zahnarzthelferin; Zahnarztassistenz

## Gastronomie (`gastronomie`)

- **Schwerpunkte:** Restaurant · Systemgastronomie · Hotel / Service  
  (`restaurant`, `systemgastronomie`, `hotel_service` · also `hotel / service`, Hotelfachmann/-frau)
- **Suchbegriffe:** Gastronomiefachkraft; Fachkraft für Gastronomie; Restaurantfachmann; Restaurantfachfrau; Fachmann für Systemgastronomie; Fachfrau für Systemgastronomie; Hotelfachmann; Hotelfachfrau; Hotelfachkraft; Gastgewerbe

## Koch / Köchin (`koch`)

- **Schwerpunkte:** Restaurantküche · Hotel / Kantine · Systemgastronomie  
  (`restaurantkueche` / `restaurantküche`, `hotel_kantinenkueche`, `systemkueche` / `systemküche`)
- **Suchbegriffe:** Koch; Köchin; Koch/Köchin; Fachkraft Küche; Fachpraktiker Küche; Küchenhilfe; Helfer/in - Küche

## Elektronik / Elektro (`elektriker`)

- **Schwerpunkte:** Energie- und Gebäudetechnik · Automatisierungs- und Systemtechnik · Informations- und Telekommunikationstechnik  
  (`gebaeudetechnik` / `gebäudetechnik`, `automatisierungstechnik`, `informationstechnik` · full DE Schwerpunkt phrases)
- **Suchbegriffe:** Elektriker; Elektrikerin; Elektroniker; Elektronikerin; Elektroinstallateur; Elektroinstallateurin; Elektrofachkraft; Industrieelektriker
