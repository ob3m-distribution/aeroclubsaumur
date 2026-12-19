"""
Inventaire de ce que l'API OpenFlyers du club laisse lire.

Appelé par .github/workflows/openflyers-inventaire.yml (lancement manuel).
Pour chaque rapport demandé (bibliothèque OpenFlyers et rapports
personnalisés du club), le script note s'il répond, ses colonnes et son
nombre de lignes. Il n'écrit JAMAIS le contenu des lignes : ni nom de
membre, ni montant ne sortent dans les journaux ou le résumé.

Mode --sonde : pour les rapports utiles au tableau de bord, décrit le
FORMAT des valeurs (chiffres -> 9, lettres -> a) et ne montre en clair que
les colonnes non personnelles listées dans VALEURS_PUBLIQUES (avions, types
de vol, terrains…), afin d'écrire l'analyse sans exposer de donnée membre.

Secrets : voir openflyers_api.py. Entrées :
    OF_GENERIQUES       plages de numéros de rapports de la bibliothèque, ex. "1-300"
    OF_PERSONNALISES    plages de numéros de rapports du club, ex. "1-60"
"""
import collections
import datetime as dt
import os
import re
import sys
import time

from openflyers_api import OpenFlyers, colonnes_et_nombre, extraire_csv

SORTIE = "inventaire-openflyers.md"
AUJOURDHUI = dt.date.today()
# Valeurs passées à tous les rapports : chacun ne lit que celles qu'il
# attend (noms tirés de la doc, section replacementList).
PARAMETRES = {
    "year": AUJOURDHUI.year,
    "startDate": f"{AUJOURDHUI.year}-01-01",
    "endDate": AUJOURDHUI.isoformat(),
    "date": AUJOURDHUI.isoformat(),
    "month": AUJOURDHUI.month,
    "numberMonth": 12,
    "accountingId": 1,
    # Paramètres demandés par d'autres rapports (refusés en HTTP 400 sans eux).
    # profileId : masque de bits des profils, 65535 = tous les profils.
    "profileId": 65535,
    "validityTypeId": 1, "oneValidityTypeId": 1, "accountId": 1, "resourceId": 3, "personId": 1,
    "rightPlacePersonId": 1, "activityTypeId": 1, "icao": "LFOD", "occupiedSeat": 0, "age": 25, "paymentType": 1,
}

# Colonnes dont les valeurs ne désignent personne : affichables en clair.
VALEURS_PUBLIQUES = {
    "Ressource", "Solo / DC", "Type d'activité", "Départ", "Arrivée", "Validité",
    "Profil", "Expiré", "Immat", "label", "Type de compte", "Type_vol", "TYPE", "YEAR",
    "Resource name", "Nom de la ressource", "name", "Sex", "Sexe", "ICAO", "Name", "NAME",
    "Réservoir", "Type de ressource", "Produit", "months", "account_name", "Num",
    "Solo_DC", "Pays", "Jeune", "Adulte", "Young", "Instruction", "CallSign", "Tank",
    "activity_type_id", "aircraft_id", "departure_icao_id", "arrival_icao_id", "validated",
    "airborne", "people_onboard", "landing_number", "id",
}
# Colonnes jamais décrites, même masquées (secrets).
INTERDITES = {"Clé secrète utilisateur Carnet.aero", "Identifiant de l'agenda google"}


def plages(texte):
    for morceau in filter(None, (m.strip() for m in texte.split(","))):
        debut, _, fin = morceau.partition("-")
        yield from range(int(debut), int(fin or debut) + 1)


def inventorier(of, personnalise, numeros):
    trouves, refus = [], {}
    for n in numeros:
        r = of.brut(n, PARAMETRES, personnalise)
        if r.status_code == 401:
            # Constaté le 19/12/2026 : après certaines requêtes refusées, OpenFlyers
            # invalide le jeton. On en redemande un et on réessaie une fois.
            of.obtenir_jeton()
            r = of.brut(n, PARAMETRES, personnalise)
        if r.status_code != 200:
            refus.setdefault(r.status_code, []).append(n)
            continue
        csv_texte, forme = extraire_csv(r.text)
        if csv_texte is None:
            trouves.append((n, forme, [], 0))
        else:
            colonnes, nb = colonnes_et_nombre(csv_texte)
            trouves.append((n, forme, colonnes, nb))
        time.sleep(0.2)
    return trouves, refus


def masque(v):
    return re.sub(r"[A-Za-zÀ-ÿ]+", "a", re.sub(r"\d", "9", v))[:40]


def sonder(of):
    an = AUJOURDHUI.year
    demandes = [
        (95, {}), (95, {"year": an - 1, "startDate": f"{an-1}-01-01", "endDate": f"{an-1}-12-31"}),
        (95, {"year": an - 2, "startDate": f"{an-2}-01-01", "endDate": f"{an-2}-12-31"}),
        (62, {}), (101, {}), (110, {}), (155, {}), (165, {}), (50, {}), (51, {}), (173, {}),
        (130, {}), (131, {}), (132, {}), (144, {}), (106, {}), (21, {}), (22, {}), (108, {}),
        (171, {}), (3, {}), (4, {}), (49, {}), (56, {}), (98, {}), (118, {}), (119, {}), (120, {}),
        (121, {}), (133, {}), (134, {}), (137, {}), (139, {}), (148, {}), (150, {}), (151, {}),
        (152, {}), (153, {}), (154, {}), (156, {}), (158, {}), (159, {}), (160, {}), (172, {}),
    ]
    md = [f"# Sonde OpenFlyers · {AUJOURDHUI:%d/%m/%Y}", "",
          "Formats masqués (9 = chiffre, a = lettres). Valeurs en clair : colonnes non personnelles seulement.", ""]
    for n, extra in demandes:
        p = dict(PARAMETRES, **extra)
        try:
            lignes = of.rapport(n, p)
        except RuntimeError as e:
            md += [f"## {n} {extra or ''}", f"Erreur : {e}", ""]
            continue
        md += [f"## {n} {extra or ''} — {len(lignes)} lignes", ""]
        if not lignes:
            continue
        for col in lignes[0].keys():
            if col in INTERDITES or col is None:
                continue
            vals = [(l.get(col) or "").strip() for l in lignes]
            vides = sum(1 for v in vals if not v)
            if col in VALEURS_PUBLIQUES:
                top = collections.Counter(v for v in vals if v).most_common(25)
                desc = "; ".join(f"{v} ×{c}" for v, c in top)
            else:
                formes = collections.Counter(masque(v) for v in vals if v).most_common(4)
                desc = "formes : " + "; ".join(f"`{f}` ×{c}" for f, c in formes)
            md.append(f"- **{col}** ({vides} vides) : {desc}")
        md.append("")
    return "\n".join(md)


def main():
    of = OpenFlyers()
    of.obtenir_jeton()
    if "--sonde" in sys.argv:
        texte = sonder(of)
    else:
        md = [f"# Inventaire OpenFlyers · {of.plateforme} · {AUJOURDHUI:%d/%m/%Y}", "",
              "Colonnes et nombre de lignes seulement : aucun contenu n'est affiché.", ""]
        for titre, personnalise, variable in (
            ("Rapports de la bibliothèque (generic_report)", False, "OF_GENERIQUES"),
            ("Rapports personnalisés du club (report)", True, "OF_PERSONNALISES"),
        ):
            numeros = list(plages(os.environ.get(variable, "")))
            if not numeros:
                continue
            trouves, refus = inventorier(of, personnalise, numeros)
            md += [f"## {titre}", "", f"{len(trouves)} rapports lisibles sur {len(numeros)} numéros essayés.", ""]
            if trouves:
                md += ["| N° | Lignes | Colonnes | Format |", "|---:|---:|---|---|"]
                for n, forme, colonnes, nb in trouves:
                    md.append(f"| {n} | {nb} | {', '.join(colonnes) or '—'} | {forme} |")
                md.append("")
            for code, liste in sorted(refus.items()):
                md.append(f"- HTTP {code} : {len(liste)} numéros ({liste[0]}…{liste[-1]})")
            md.append("")
        texte = "\n".join(md)
    with open(SORTIE, "w", encoding="utf-8") as f:
        f.write(texte)
    resume = os.environ.get("GITHUB_STEP_SUMMARY")
    if resume:
        with open(resume, "a", encoding="utf-8") as f:
            f.write(texte)
    print(texte)


if __name__ == "__main__":
    main()
