"""
Tableau de bord OpenFlyers (bêta, réservé au bureau).

Appelé plusieurs fois par jour par .github/workflows/openflyers-tableau.yml :
  1. lit les rapports utiles de l'API OpenFlyers (lecture seule) ;
  2. les analyse (comparaisons d'une année sur l'autre, projections,
     concentration de l'activité, croisements vols × validités, etc.) ;
  3. produit un fragment HTML autonome (graphiques SVG compris) ;
  4. le dépose par SFTP dans site/donnees-openflyers/ (prod et dev),
     dossier fermé au web : seule la page tableau-de-bord.php le lit,
     après avoir vérifié que le membre connecté y a droit.

Les secrets OpenFlyers : voir openflyers_api.py. Dépôt SFTP : DEPLOY_HOST,
DEPLOY_USER, DEPLOY_PASSWORD, DEPLOY_PATH (dev), DEPLOY_PATH_PROD (prod).

Usage :
    python openflyers_sync.py               # lit l'API, analyse, dépose
    python openflyers_sync.py --local F.json  # analyse un jeu de données local
                                               # (tests), écrit tableau.html
"""
import collections
import datetime as dt
import html
import json
import math
import os
import re
import statistics
import sys
import unicodedata
from zoneinfo import ZoneInfo

FICHIER = "tableau.html"
# Rapports personnalisés créés par le club dans OpenFlyers (numéros fournis par le club,
# variables GitHub OF_RAPPORT_SOLDES / OF_RAPPORT_RESERVATIONS). 0 = pas encore créé.
RAPPORT_SOLDES = int(os.environ.get("OF_RAPPORT_SOLDES") or 0)
RAPPORT_RESERVATIONS = int(os.environ.get("OF_RAPPORT_RESERVATIONS") or 0)
DOSSIER_DISTANT = "donnees-openflyers"
BASE_TERRAIN = "LFOD"
MOIS = ["janv.", "févr.", "mars", "avr.", "mai", "juin", "juil.", "août", "sept.", "oct.", "nov.", "déc."]
MOIS_LONGS = ["janvier", "février", "mars", "avril", "mai", "juin", "juillet", "août", "septembre", "octobre", "novembre", "décembre"]
JOURS = ["lun.", "mar.", "mer.", "jeu.", "ven.", "sam.", "dim."]
VALIDITES_CLES = ["Visite Médicale", "Licence Fédérale", "Single Engine Piston (SEP)", "Cotisation annuelle"]
COULEURS = {"n": "#14294D", "n1": "#5B9BD5", "n2": "#BFC8D4", "or": "#B08D2C", "alerte": "#A1322B", "ok": "#1D7A55"}

# ---------------------------------------------------------------------------
#  Lecture de l'API
# ---------------------------------------------------------------------------


def collecter(aujourdhui):
    from openflyers_api import OpenFlyers
    of = OpenFlyers()
    an = aujourdhui.year
    base = {"year": an, "startDate": f"{an}-01-01", "endDate": aujourdhui.isoformat(),
            "date": aujourdhui.isoformat(), "month": aujourdhui.month, "numberMonth": 12, "accountingId": 1}

    def annee(a):
        return dict(base, year=a, startDate=f"{a}-01-01", endDate=f"{a}-12-31")

    d = {}
    for cle, num, p in [
        ("vols_n", 95, base), ("vols_n1", 95, annee(an - 1)), ("vols_n2", 95, annee(an - 2)),
        ("activites", 62, base), ("avions", 101, base),
        # 110 renvoie les réservations entre startDate et endDate : on vise les 30 prochains jours.
        ("reservations", 110, dict(base, startDate=aujourdhui.isoformat(), endDate=(aujourdhui + dt.timedelta(days=30)).isoformat())),
        ("heures_annees", 56, base), ("mouvements_base", 121, base),
        ("validites", 155, base), ("heures_profil", 51, base), ("cellule", 173, base),
        ("comptes", 130, base), ("recettes", 131, base), ("encaissements", 132, base),
        ("soldes_types", 144, base), ("membres", 106, base), ("terrains", 118, base),
        ("mouvements", 120, base),
    ]:
        try:
            d[cle] = of.rapport(num, p)
        except RuntimeError as e:
            print(f"  {cle} : {e}")
            d[cle] = []
        print(f"  {cle} (rapport {num}) : {len(d[cle])} lignes")
    for cle, num in (("soldes_pilotes", RAPPORT_SOLDES), ("reservations_futures", RAPPORT_RESERVATIONS)):
        if num:
            try:
                d[cle] = of.rapport(num, base, personnalise=True)
                print(f"  {cle} (rapport personnalisé {num}) : {len(d[cle])} lignes")
            except RuntimeError as ex:
                print(f"  {cle} (rapport personnalisé {num}) : {ex}")
    # Rien de secret ni d'inutile ne quitte cette fonction.
    for m in d["membres"]:
        for c in ("Clé secrète utilisateur Carnet.aero", "Identifiant de l'agenda google", "Login",
                  "Adresse", "Téléphone personnel", "Téléphone professionnel", "Téléphone portable",
                  "E-mail", "Identifiant Utilisateur Carnet.aero", "Code identifiant"):
            m.pop(c, None)
    return d


# ---------------------------------------------------------------------------
#  Outils de lecture
# ---------------------------------------------------------------------------


def date_fr(v):
    v = (v or "").strip()
    for f in ("%d/%m/%Y %H:%M", "%d/%m/%Y", "%Y-%m-%d %H:%M:%S", "%Y-%m-%d %H:%M", "%Y-%m-%d"):
        try:
            return dt.datetime.strptime(v.split(".")[0], f)
        except ValueError:
            pass
    return None


def minutes(v):
    m = re.match(r"^\s*(-?\d+):(\d{2})\s*$", v or "")
    return int(m.group(1)) * 60 + int(m.group(2)) if m else 0


def nombre(v):
    try:
        return float((v or "0").replace(" ", "").replace(",", "."))
    except ValueError:
        return 0.0


def cle_nom(v):
    """Clé de rapprochement des noms entre rapports (ordre, accents, casse)."""
    v = re.sub(r"\(.*?\)", " ", v or "")
    v = unicodedata.normalize("NFKD", v).encode("ascii", "ignore").decode().lower()
    return " ".join(sorted(re.findall(r"[a-z0-9]+", v)))


def joli_nom(v):
    v = re.sub(r"\(.*?\)", "", v or "").strip()
    return re.sub(r"\s+", " ", v)


def e(v):
    return html.escape(str(v), quote=True)


def h(mn):
    """Minutes -> « 12 h 05 »."""
    mn = int(round(mn))
    return f"{fr(mn // 60)} h {mn % 60:02d}"


def hh(mn):
    """Minutes -> heures arrondies « 1 234 h »."""
    return f"{fr(mn / 60, 0)} h"


def fr(x, dec=0):
    s = f"{x:,.{dec}f}".replace(",", " ").replace(".", ",")
    return s.replace(" ", " ")


def euros(x, dec=0):
    return fr(x, dec) + " €"


def pct(x, signe=True):
    s = fr(x * 100, 0) + " %"
    return ("+" + s if x > 0 else s) if signe else s


# ---------------------------------------------------------------------------
#  Analyse
# ---------------------------------------------------------------------------


def vols(lignes):
    out = []
    for l in lignes:
        d = date_fr(l.get("Date de début"))
        if not d:
            continue
        types = [t.strip() for t in (l.get("Type d'activité") or "").split(",") if t.strip()]
        out.append({
            "date": d, "avion": (l.get("Ressource") or "").strip(),
            "gauche": joli_nom(l.get("Place gauche")), "droite": joli_nom(l.get("Place droite")),
            "dc": (l.get("Solo / DC") or "").strip().upper() == "D",
            "min": minutes(l.get("Durée")), "types": types,
            "dep": (l.get("Départ") or "").strip(), "arr": (l.get("Arrivée") or "").strip(),
            "att": int(nombre(l.get("Nombre d'atterrissages"))),
            "pob": int(nombre(l.get("Nombre de personnes à bord"))),
        })
    return out


def categorie(v):
    t = " ".join(v["types"]).lower()
    if "découverte" in t or "baptême" in t or "initiation" in t:
        return "Vols découverte et initiation"
    if v["dc"] or "instruction" in t or "solo supervisé" in t:
        return "Formation (instruction et solo supervisé)"
    if "convoyage" in t or "maintenance" in t:
        return "Convoyage et maintenance"
    if "navigation" in t:
        return "Navigation"
    return "Vols locaux"


def analyser(d, aujourdhui):
    an = aujourdhui.year
    jour_an = aujourdhui.timetuple().tm_yday
    V = {an: vols(d.get("vols_n", [])), an - 1: vols(d.get("vols_n1", [])), an - 2: vols(d.get("vols_n2", []))}
    A = {"an": an, "aujourdhui": aujourdhui}

    def a_date(vs, annee):
        lim = dt.date(annee, 1, 1) + dt.timedelta(days=jour_an - 1)
        return [v for v in vs if v["date"].date() <= lim]

    # ---- Volumes et comparaisons à date --------------------------------
    tot = {a: sum(v["min"] for v in vs) for a, vs in V.items()}
    adate = {a: sum(v["min"] for v in a_date(vs, a)) for a, vs in V.items()}
    nb_adate = {a: len(a_date(vs, a)) for a, vs in V.items()}
    A["heures"] = {"n": tot[an], "n1_adate": adate[an - 1], "n1": tot[an - 1], "n2": tot[an - 2],
                   "n2_adate": adate[an - 2], "vols_n": len(V[an]), "vols_n1_adate": nb_adate[an - 1]}
    evol = (tot[an] / adate[an - 1] - 1) if adate[an - 1] else 0
    A["heures"]["evol"] = evol
    # Projection : à date cette année × (total N-1 / à date N-1), moyenne avec N-2 si dispo.
    ratios = [tot[a] / adate[a] for a in (an - 1, an - 2) if adate[a]]
    A["heures"]["projection"] = tot[an] * (sum(ratios) / len(ratios)) if ratios else tot[an]

    # Cumul jour par jour pour la courbe
    def cumul(vs):
        par_jour = collections.Counter()
        for v in vs:
            par_jour[v["date"].timetuple().tm_yday] += v["min"]
        c, out = 0, []
        for j in range(1, 367):
            c += par_jour.get(j, 0)
            out.append(c)
        return out
    A["cumul"] = {a: cumul(vs) for a, vs in V.items()}

    # Par mois
    A["mois"] = {a: [sum(v["min"] for v in vs if v["date"].month == m) for m in range(1, 13)] for a, vs in V.items()}

    # Historique long : totaux annuels d'OpenFlyers (rapport 56, lignes « Monthly »).
    # À défaut, rapport 62, dont la durée est en dixièmes de minute (contrôle du 19/12/2026).
    hist = collections.Counter()
    for r in d.get("heures_annees", []):
        if (r.get("TYPE") or "").strip() == "Monthly":
            hist[int(nombre(r.get("YEAR")))] = minutes(r.get("Total"))
    if not hist:
        for r in d.get("activites", []):
            dd = date_fr(r.get("start_date"))
            if dd:
                hist[dd.year] += nombre(r.get("duration")) / 10
    A["historique"] = dict(sorted(hist.items()))
    # Activités saisies mais pas encore validées dans OpenFlyers (rapport 62)
    A["non_validees"] = sum(1 for r in d.get("activites", [])
                            if (r.get("validated") or "").strip() == "0" and (date_fr(r.get("start_date")) or dt.datetime(1970, 1, 1)).year == an)

    # Tendance : régression linéaire sur les 24 derniers mois complets
    serie = []
    for a in (an - 2, an - 1, an):
        for m in range(1, 13):
            if dt.date(a, m, 1) < dt.date(an, aujourdhui.month, 1):
                serie.append(A["mois"][a][m - 1] / 60)
    serie = serie[-24:]
    if len(serie) >= 6:
        xs = list(range(len(serie)))
        mx, my = statistics.mean(xs), statistics.mean(serie)
        pente = sum((x - mx) * (y - my) for x, y in zip(xs, serie)) / sum((x - mx) ** 2 for x in xs)
        A["tendance_h_mois"] = pente
    else:
        A["tendance_h_mois"] = 0

    # ---- Répartitions --------------------------------------------------
    vn = V[an]
    A["categories"] = collections.Counter()
    for v in vn:
        A["categories"][categorie(v)] += v["min"]
    A["categories_n1"] = collections.Counter()
    for v in a_date(V[an - 1], an - 1):
        A["categories_n1"][categorie(v)] += v["min"]
    durees = [v["min"] for v in vn if v["min"] > 0]
    A["duree_moy"] = statistics.mean(durees) if durees else 0
    A["duree_med"] = statistics.median(durees) if durees else 0
    A["part_dc"] = sum(v["min"] for v in vn if v["dc"]) / tot[an] if tot[an] else 0
    A["vd"] = sum(1 for v in vn if categorie(v) == "Vols découverte et initiation")
    A["vd_n1"] = sum(1 for v in a_date(V[an - 1], an - 1) if categorie(v) == "Vols découverte et initiation")
    # Carte de chaleur jour × heure de départ (sur 2 ans glissants pour lisser)
    chaleur = [[0] * 24 for _ in range(7)]
    for v in vn + V[an - 1]:
        chaleur[v["date"].weekday()][v["date"].hour] += 1
    A["chaleur"] = chaleur
    A["jours"] = [sum(chaleur[j]) for j in range(7)]

    # ---- Flotte ------------------------------------------------------
    avions = sorted({v["avion"] for v in vn} | {r.get("name", "").strip() for r in d.get("avions", []) if r.get("name")})
    jours_ecoules = max(1, (aujourdhui - dt.date(an, 1, 1)).days + 1)
    flotte = []
    for av in avions:
        mn = sum(v["min"] for v in vn if v["avion"] == av)
        mn1 = sum(v["min"] for v in a_date(V[an - 1], an - 1) if v["avion"] == av)
        nb = sum(1 for v in vn if v["avion"] == av)
        jours = len({v["date"].date() for v in vn if v["avion"] == av})
        flotte.append({"avion": av, "min": mn, "min_n1": mn1, "vols": nb,
                       "mois": [sum(v["min"] for v in vn if v["avion"] == av and v["date"].month == m) / 60 for m in range(1, 13)],
                       "duree": mn / nb if nb else 0, "jours": jours, "taux_jours": jours / jours_ecoules})
    A["flotte"] = sorted(flotte, key=lambda x: -x["min"])
    A["cellule"] = [(r.get("Nom", ""), r.get("Heures totales cellule", "")) for r in d.get("cellule", [])]

    # ---- Pilotes -----------------------------------------------------
    pil = collections.defaultdict(lambda: {"min": 0, "solo": 0, "dc": 0, "vols": 0, "dernier": None, "nom": ""})
    for v in vn:
        p = pil[cle_nom(v["gauche"])]
        p["nom"] = v["gauche"]
        p["min"] += v["min"]
        p["vols"] += 1
        p["dc" if v["dc"] else "solo"] += v["min"]
        p["dernier"] = max(p["dernier"] or v["date"], v["date"])
    A["pilotes_actifs"] = len(pil)
    pil_n1 = {cle_nom(v["gauche"]) for v in a_date(V[an - 1], an - 1)}
    A["pilotes_actifs_n1"] = len(pil_n1)
    parts = sorted((p["min"] for p in pil.values()), reverse=True)
    total = sum(parts) or 1
    top = max(1, math.ceil(len(parts) * 0.2))
    A["pareto_20"] = sum(parts[:top]) / total
    # Indice de Gini (0 = activité parfaitement répartie, 1 = un seul pilote vole)
    if len(parts) > 1:
        s = sorted(parts)
        n = len(s)
        A["gini"] = (2 * sum((i + 1) * x for i, x in enumerate(s)) / (n * sum(s))) - (n + 1) / n
    else:
        A["gini"] = 0
    tranches = [("< 5 h", 0, 300), ("5 – 10 h", 300, 600), ("10 – 20 h", 600, 1200), ("20 – 40 h", 1200, 2400), ("≥ 40 h", 2400, 10 ** 9)]
    A["tranches"] = [(lib, sum(1 for x in parts if lo <= x < hi)) for lib, lo, hi in tranches]
    A["heures_moy_pilote"] = statistics.mean(parts) if parts else 0
    A["heures_med_pilote"] = statistics.median(parts) if parts else 0

    # Pilotes qui ont volé l'an dernier mais plus depuis 90 jours : risque de départ
    derniers = {}
    for v in V[an - 1] + vn:
        k = cle_nom(v["gauche"])
        if k and (k not in derniers or v["date"] > derniers[k][0]):
            derniers[k] = (v["date"], v["gauche"])
    A["inactifs"] = sorted(
        [(nom, d0) for d0, nom in derniers.values() if (aujourdhui - d0.date()).days > 90],
        key=lambda x: x[1], reverse=True)

    # Élèves : profil « Elève » (rapport 51), rythme de formation
    eleves = {cle_nom(r.get("Nom")) for r in d.get("heures_profil", []) if (r.get("Profil") or "").strip() == "Elève"}
    suivi = []
    for k in eleves:
        p = pil.get(k)
        dern = derniers.get(k)
        suivi.append({"nom": (p or {}).get("nom") or (dern[1] if dern else k.title()),
                      "dc": (p or {}).get("dc", 0), "solo": (p or {}).get("solo", 0),
                      "dernier": dern[0] if dern else None})
    A["eleves"] = sorted(suivi, key=lambda x: x["dernier"] or dt.datetime(1970, 1, 1))

    # Instructeurs : heures en place droite sur les vols en double commande
    instr = collections.Counter()
    for v in vn:
        if v["dc"] and v["droite"]:
            instr[v["droite"]] += v["min"]
    A["instructeurs"] = instr.most_common()

    # ---- Validités ---------------------------------------------------
    lim = collections.defaultdict(dict)  # personne -> type -> date limite la plus lointaine
    noms = {}
    for r in d.get("validites", []):
        t = (r.get("Validité") or "").strip()
        k = cle_nom(r.get("Nom complet"))
        noms[k] = joli_nom(r.get("Nom complet"))
        dl = date_fr(r.get("Limite de validité"))
        if t and dl and (t not in lim[k] or dl > lim[k][t]):
            lim[k][t] = dl
    actifs = {cle_nom(v["gauche"]): v["gauche"] for v in vn + V[an - 1]
              if (aujourdhui - v["date"].date()).days <= 365}
    alertes = []
    for k, nom in actifs.items():
        for t in VALIDITES_CLES:
            dl = lim.get(k, {}).get(t)
            if dl is None:
                continue
            jours = (dl.date() - aujourdhui).days
            # Licence fédérale et cotisation expirent toutes le 31/12 : n'alerter qu'une fois expirées.
            annuelle = t in ("Licence Fédérale", "Cotisation annuelle")
            if jours < 0 or (not annuelle and jours <= 60):
                alertes.append({"nom": nom, "type": t, "limite": dl, "jours": jours})
    A["alertes_validites"] = sorted(alertes, key=lambda x: x["jours"])
    # Croisement : vols en commandant de bord (solo) après la limite connue
    hors = []
    for v in vn:
        if v["dc"]:
            continue
        k = cle_nom(v["gauche"])
        for t in ("Visite Médicale", "Single Engine Piston (SEP)"):
            dl = lim.get(k, {}).get(t)
            if dl and v["date"] > dl + dt.timedelta(days=1):
                hors.append({"nom": v["gauche"], "type": t, "limite": dl, "date": v["date"], "avion": v["avion"]})
    A["vols_hors_validite"] = sorted(hors, key=lambda x: x["date"], reverse=True)
    # Expérience récente (3 atterrissages en 90 j) des pilotes qui emportent des passagers
    rec = []
    for k, nom in actifs.items():
        att90 = sum(v["att"] for v in vn + V[an - 1] if cle_nom(v["gauche"]) == k and not v["dc"]
                    and 0 <= (aujourdhui - v["date"].date()).days <= 90)
        pax = any(v["pob"] > 1 and not v["dc"] for v in vn if cle_nom(v["gauche"]) == k)
        if pax and att90 < 3:
            rec.append({"nom": nom, "att": att90})
    A["experience_recente"] = sorted(rec, key=lambda x: x["att"])

    # ---- Finances ----------------------------------------------------
    pilotes_cpt = []
    # Source fiable : rapport personnalisé « soldes pilotes » (fonction sumAccountEntry d'OpenFlyers,
    # identique à l'écran Utilisateurs). Le rapport 130 ne l'est pas : il part du dernier arrêté
    # comptable et diffère de l'écran Utilisateurs (constaté le 19/12/2026).
    A["soldes_fiables"] = bool(d.get("soldes_pilotes"))
    for r in d.get("soldes_pilotes", []):
        pilotes_cpt.append({"nom": joli_nom(r.get("Nom")), "solde": nombre(r.get("Solde"))})
    for r in ([] if A["soldes_fiables"] else d.get("comptes_inutilise", [])):
        nom = r.get("Nom") or ""
        # Comptes clients/pilotes = classe 411 (les comptes « Nom (login) » existent aussi en 6xx/7xx).
        # Comptes des pilotes utilisateurs : classe 411 ET un identifiant de connexion « (login) »
        # (les 411 sans login sont des clients extérieurs, comptés à part par OpenFlyers).
        if not ((r.get("Code_comptable") or "").strip().startswith("411") and re.search(r"\(.+\)", nom)):
            continue
        solde = nombre(r.get("Credit")) - nombre(r.get("Debit"))
        pilotes_cpt.append({"nom": joli_nom(nom), "solde": solde})
    A["comptes_pilotes"] = pilotes_cpt
    A["debiteurs"] = sorted([c for c in pilotes_cpt if c["solde"] < -0.5], key=lambda x: x["solde"])
    A["du"] = -sum(c["solde"] for c in A["debiteurs"])
    A["avances"] = sum(c["solde"] for c in pilotes_cpt if c["solde"] > 0.5)
    A["soldes_types"] = [(r.get("Type de compte", ""), nombre(r.get("Solde"))) for r in d.get("soldes_types", [])]
    mois_col = ["Janu", "Febr", "Marc", "April", "May", "June", "July", "Augu", "Sept", "Octo", "Nove", "Dece"]
    rec_cat = []
    for r in d.get("recettes", []):
        vals = [nombre(r.get(c) or r.get(c[:4])) for c in mois_col]
        if any(vals):
            rec_cat.append((r.get("account_name", "").strip(), vals))
    A["recettes"] = sorted(rec_cat, key=lambda x: -sum(x[1]))
    # Recette par heure de vol, avion par avion (comptes « Immat - Heures de vol »)
    rph = []
    for nom, vals in A["recettes"]:
        m = re.match(r"^(F-[A-Z]{4}) - Heures de vol", nom)
        if m:
            f = next((x for x in A["flotte"] if x["avion"] == m.group(1)), None)
            if f and f["min"]:
                rph.append((m.group(1), sum(vals), sum(vals) / (f["min"] / 60)))
    A["recette_heure"] = rph
    enc = []
    for r in d.get("encaissements", []):
        if not (r.get("Num") or "").strip().isdigit():
            continue
        vals = [nombre(r.get(c[:4]) or r.get(c)) for c in ["Janu", "Febr", "Marc", "Apri", "May", "June", "July", "Augu", "Sept", "Octo", "Nove", "Dece"]]
        enc.append((r.get("name", "").strip(), sum(vals), vals))
    A["encaissements"] = sorted(enc, key=lambda x: -x[1])

    # ---- Réservations à venir ----------------------------------------
    resa = []
    for r in d.get("reservations", []):
        d0 = date_fr(r.get("Start date"))
        if not d0 or d0.date() < aujourdhui:
            continue
        duree_h = nombre(r.get("booking duration"))
        resa.append({"avion": r.get("Resource name", "").strip(), "debut": d0, "heures": duree_h,
                     "pilote": f'{(r.get("First name") or "").strip()} {(r.get("Last name") or "").strip()}'.strip()})
    A["reservations"] = sorted(resa, key=lambda x: x["debut"])
    # Rapport personnalisé « réservations à venir » (le 110 ne donne que des réservations passées).
    futures = []
    for r in d.get("reservations_futures", []):
        d0, d1 = date_fr(r.get("Debut")), date_fr(r.get("Fin"))
        if not d0:
            continue
        futures.append({"avion": (r.get("Ressource") or "").strip(), "debut": d0, "fin": d1,
                        "minutes": nombre(r.get("Duree minutes")), "gauche": joli_nom(r.get("Place gauche")),
                        "droite": joli_nom(r.get("Place droite")), "types": (r.get("Type activite") or "").strip()})
    A["reservations_futures"] = sorted(futures, key=lambda x: x["debut"])
    horizon = [aujourdhui + dt.timedelta(days=i) for i in range(14)]
    occ = {}
    for av in avions:
        h_res = sum(min(r["heures"], 10) for r in resa if r["avion"] == av and r["debut"].date() in horizon)
        occ[av] = h_res / (14 * 10)  # 10 h de vol possibles par jour, ordre de grandeur
    A["occupation"] = occ

    # ---- Membres et terrains -------------------------------------------
    pers = {}
    for r in d.get("membres", []):
        pid = (r.get("ID") or "").strip()
        if pid and pid not in pers:
            pers[pid] = r
    ages, sexes, deps, profils = [], collections.Counter(), collections.Counter(), collections.Counter()
    # Membres actifs : cotisation annuelle non expirée ou au moins un vol dans les 12 derniers mois.
    cles_actives = {k for k, t in lim.items() if t.get("Cotisation annuelle") and t["Cotisation annuelle"].date() >= aujourdhui}
    cles_actives |= {cle_nom(v["gauche"]) for v in vn + V[an - 1] if (aujourdhui - v["date"].date()).days <= 365}
    cles_actives |= {cle_nom(v["droite"]) for v in vn + V[an - 1] if v["droite"] and (aujourdhui - v["date"].date()).days <= 365}
    pers = {pid: r for pid, r in pers.items() if cle_nom(r.get("Nom complet")) in cles_actives}
    for r in pers.values():
        dn = date_fr(r.get("Date de naissance"))
        if dn and 1920 < dn.year < an:
            ages.append((aujourdhui - dn.date()).days / 365.25)
        sexes[(r.get("Sexe") or "?").strip() or "?"] += 1
        cp = (r.get("Code postal") or "").strip()
        if re.match(r"^\d{5}$", cp):
            deps[cp[:2]] += 1
        for p in (r.get("Profil") or "").split(","):
            if p.strip():
                profils[p.strip()] += 1
    A["membres_total"] = len(pers)
    cotis = sum(1 for k, t in lim.items() if t.get("Cotisation annuelle") and t["Cotisation annuelle"].date() >= aujourdhui)
    A["cotisants"] = cotis
    A["ages"] = ages
    A["sexes"] = sexes
    A["departements"] = deps.most_common(8)
    A["profils"] = profils.most_common()
    noms_terrains = {(r.get("ICAO") or "").strip(): (r.get("Name") or "").strip().title() for r in d.get("terrains", [])}
    dest = collections.Counter(v["arr"] for v in vn if v["arr"] and v["arr"] != BASE_TERRAIN)
    A["destinations"] = [(c, noms_terrains.get(c, ""), n) for c, n in dest.most_common(12)]
    A["nb_terrains"] = len(dest)
    mv = d.get("mouvements", [])
    A["atterrissages_base"] = int(nombre(list(mv[0].values())[-1])) if mv else 0
    mb = d.get("mouvements_base", [])
    A["mouvements_base"] = int(nombre(list(mb[0].values())[0])) if mb else 0
    return A


# ---------------------------------------------------------------------------
#  Graphiques SVG (sans bibliothèque, aux couleurs du site)
#  Bleu nuit = année en cours, bleu ciel = an dernier, or = repères.
# ---------------------------------------------------------------------------

PALETTE = ["#14294D", "#5B9BD5", "#B08D2C", "#AED0EC", "#D8BC6A", "#78859A", "#1C5A8C", "#8C6E1F"]
_ids = [0]


def _id(prefixe):
    _ids[0] += 1
    return f"{prefixe}{_ids[0]}"


def _echelle(vmax, crans=5):
    """Pas « rond » et sommet d'axe pour ~crans graduations."""
    if vmax <= 0:
        return 1, 1
    brut = vmax / crans
    p = 10 ** math.floor(math.log10(brut))
    pas = next(m * p for m in (1, 2, 2.5, 5, 10) if m * p >= brut)
    return pas, math.ceil(vmax / pas) * pas


def _court(v):
    """1 234 -> « 1,2 k » au-delà de 10 000, sinon entier."""
    return f"{fr(v / 1000, 1)} k" if abs(v) >= 10000 else fr(v)


def _degrade(id_, haut, bas, op_haut=1, op_bas=1, vertical=True):
    x2, y2 = ("0", "1") if vertical else ("1", "0")
    return (f'<linearGradient id="{id_}" x1="0" y1="0" x2="{x2}" y2="{y2}">'
            f'<stop offset="0" stop-color="{haut}" stop-opacity="{op_haut}"/>'
            f'<stop offset="1" stop-color="{bas}" stop-opacity="{op_bas}"/></linearGradient>')


def _barre(x, y, l, hgt, r=4):
    """Rectangle aux coins supérieurs arrondis."""
    r = min(r, l / 2, hgt)
    return (f"M{x:.1f},{y + hgt:.1f}V{y + r:.1f}Q{x:.1f},{y:.1f} {x + r:.1f},{y:.1f}"
            f"H{x + l - r:.1f}Q{x + l:.1f},{y:.1f} {x + l:.1f},{y + r:.1f}V{y + hgt:.1f}Z")


def _lisse(pts):
    """Polyligne -> courbe de Bézier douce (Catmull-Rom)."""
    if len(pts) < 3:
        return "M" + " L".join(f"{x:.1f},{y:.1f}" for x, y in pts)
    d = f"M{pts[0][0]:.1f},{pts[0][1]:.1f}"
    for i in range(len(pts) - 1):
        p0, p1, p2 = pts[max(i - 1, 0)], pts[i], pts[i + 1]
        p3 = pts[min(i + 2, len(pts) - 1)]
        c1 = (p1[0] + (p2[0] - p0[0]) / 6, p1[1] + (p2[1] - p0[1]) / 6)
        c2 = (p2[0] - (p3[0] - p1[0]) / 6, p2[1] - (p3[1] - p1[1]) / 6)
        d += f"C{c1[0]:.1f},{c1[1]:.1f} {c2[0]:.1f},{c2[1]:.1f} {p2[0]:.1f},{p2[1]:.1f}"
    return d


def _ouvrir(largeur, hauteur, defs=""):
    return ['<div class="tb-graph">' + f'<svg class="tb-svg" viewBox="0 0 {largeur} {hauteur}" role="img">'
            + (f"<defs>{defs}</defs>" if defs else "")]


def svg_mois(n, n1, etiquettes, an, unite="h", hauteur=270, largeur=760, fmt=None, en_cours=None):
    """Barres mensuelles : l'an dernier en fond clair, l'année en cours par-dessus,
    valeur au-dessus et évolution sous chaque mois."""
    fmt = fmt or (lambda v: fr(v))
    g, b, t = 46, 50, 26
    vmax = max([v for v in n + (n1 or []) if v is not None] + [1])
    pas, haut = _echelle(vmax)
    gid, gid1 = _id("gn"), _id("gm")
    out = _ouvrir(largeur, hauteur, _degrade(gid, "#2B4A7E", "#14294D") + _degrade(gid1, "#C9DDF0", "#AED0EC"))
    Y = lambda v: hauteur - b - v / haut * (hauteur - b - t)
    v = 0
    while v <= haut + 1e-9:
        out.append(f'<line x1="{g}" x2="{largeur-6}" y1="{Y(v):.1f}" y2="{Y(v):.1f}" class="tb-grille"/>'
                   f'<text x="{g-8}" y="{Y(v)+4:.1f}" text-anchor="end" class="tb-axe">{_court(v)}</text>')
        v += pas
    lg = (largeur - g - 10) / len(etiquettes)
    for i, lib in enumerate(etiquettes):
        cx = g + 5 + i * lg + lg / 2
        if n1 and n1[i]:
            l1 = lg * .72
            out.append(f'<path d="{_barre(cx - l1/2, Y(n1[i]), l1, hauteur - b - Y(n1[i]), 5)}" fill="url(#{gid1})">'
                       f'<title>{an-1} · {e(lib)} : {fmt(n1[i])} {unite}</title></path>')
        if n[i] is not None:
            l0 = lg * .42
            out.append(f'<path d="{_barre(cx - l0/2, Y(n[i]), l0, hauteur - b - Y(n[i]), 4)}" fill="url(#{gid})">'
                       f'<title>{an} · {e(lib)} : {fmt(n[i])} {unite}</title></path>')
            out.append(f'<text x="{cx:.1f}" y="{Y(n[i]) - 6:.1f}" text-anchor="middle" class="tb-val">{_court(n[i])}</text>')
            if i == en_cours:
                out.append(f'<text x="{cx:.1f}" y="{hauteur - 12}" text-anchor="middle" class="tb-axe">en cours</text>')
            elif n1 and n1[i]:
                ev = n[i] / n1[i] - 1
                out.append(f'<text x="{cx:.1f}" y="{hauteur - 12}" text-anchor="middle" class="tb-ev tb-ev--{"ok" if ev >= 0 else "ko"}">'
                           f'{"▲" if ev >= 0 else "▼"} {fr(abs(ev) * 100)} %</text>')
        out.append(f'<text x="{cx:.1f}" y="{hauteur - 30}" text-anchor="middle" class="tb-axe">{e(lib)}</text>')
    out.append("</svg></div>")
    leg = [(str(an), "#14294D")] + ([(f"{an-1}", "#AED0EC")] if n1 else [])
    return "".join(out) + legende(leg)


def svg_cumul(series, aujourdhui_j, projection=None, hauteur=300, largeur=760):
    """Heures cumulées : series = [(libellé, couleur, cumul ×366, jusqu'au jour, style)]
    style : 'plein' (aire en dégradé), 'ligne', 'pointille'."""
    g, b, t, d = 54, 30, 22, 96
    vmax = max([s[2][s[3] - 1] for s in series] + [projection or 0, 60]) / 60
    pas, haut = _echelle(vmax)
    X = lambda j: g + (j / 365) * (largeur - g - d)
    Y = lambda v: hauteur - b - (v / 60) / haut * (hauteur - b - t)
    gid = _id("ga")
    out = _ouvrir(largeur, hauteur, _degrade(gid, "#14294D", "#14294D", .28, 0))
    v = 0
    while v <= haut + 1e-9:
        y = hauteur - b - v / haut * (hauteur - b - t)
        out.append(f'<line x1="{g}" x2="{largeur-d+6}" y1="{y:.1f}" y2="{y:.1f}" class="tb-grille"/>'
                   f'<text x="{g-8}" y="{y+4:.1f}" text-anchor="end" class="tb-axe">{fr(v)} h</text>')
        v += pas
    for m in range(12):
        j = (dt.date(2023, m + 1, 1) - dt.date(2023, 1, 1)).days
        out.append(f'<line x1="{X(j):.1f}" x2="{X(j):.1f}" y1="{hauteur-b}" y2="{hauteur-b+4}" class="tb-grille"/>'
                   f'<text x="{X(j)+15:.1f}" y="{hauteur-10}" text-anchor="middle" class="tb-axe">{MOIS[m]}</text>')
    etiquettes = []
    for nom, coul, cum, jusqu, style in series:
        pts = [(X(j), Y(cum[j])) for j in range(0, jusqu, 7)] + [(X(jusqu - 1), Y(cum[jusqu - 1]))]
        chemin = _lisse(pts)
        if style == "plein":
            out.append(f'<path d="{chemin}L{X(jusqu-1):.1f},{hauteur-b}L{X(0):.1f},{hauteur-b}Z" fill="url(#{gid})"/>')
        dash = ' stroke-dasharray="5 5"' if style == "pointille" else ""
        ep = 3.5 if style == "plein" else 2.4
        out.append(f'<path d="{chemin}" fill="none" stroke="{coul}" stroke-width="{ep}" stroke-linecap="round"{dash}/>')
        fx, fy = X(jusqu - 1), Y(cum[jusqu - 1])
        out.append(f'<circle cx="{fx:.1f}" cy="{fy:.1f}" r="{5 if style == "plein" else 3.5}" fill="#fff" stroke="{coul}" stroke-width="2.5">'
                   f'<title>{e(nom)} : {h(cum[jusqu-1])}</title></circle>')
        if jusqu >= 365:
            etiquettes.append((fy, nom, cum[jusqu - 1], coul))
    if projection:
        x0, y0 = X(aujourdhui_j - 1), Y(series[-1][2][aujourdhui_j - 1])
        out.append(f'<path d="M{x0:.1f},{y0:.1f}L{X(365):.1f},{Y(projection):.1f}" stroke="#14294D" stroke-width="2" stroke-dasharray="2 5" stroke-linecap="round" fill="none"/>'
                   f'<circle cx="{X(365):.1f}" cy="{Y(projection):.1f}" r="3.5" fill="#14294D"/>')
        etiquettes.append((Y(projection), f"{series[-1][0]} projeté", projection, "#14294D"))
    # Étiquettes de fin de courbe, écartées pour ne pas se chevaucher
    etiquettes.sort()
    dernier = -99
    for y, nom, val, coul in etiquettes:
        y = max(y, dernier + 32)
        dernier = y
        out.append(f'<text x="{largeur-d+12}" y="{y-2:.1f}" class="tb-fin" fill="{coul}">{e(nom)}</text>'
                   f'<text x="{largeur-d+12}" y="{y+12:.1f}" class="tb-fin-v">{hh(val)}</text>')
    xa = X(aujourdhui_j)
    out.append(f'<line x1="{xa:.1f}" x2="{xa:.1f}" y1="{t-8}" y2="{hauteur-b}" stroke="#B08D2C" stroke-width="1.5" stroke-dasharray="3 3"/>'
               f'<rect x="{xa-34:.1f}" y="{t-20}" width="68" height="17" rx="8.5" fill="#B08D2C"/>'
               f'<text x="{xa:.1f}" y="{t-8}" text-anchor="middle" class="tb-badge">aujourd’hui</text>')
    out.append("</svg></div>")
    return "".join(out)


def svg_colonnes(items, unite_fmt, couleur="#5B9BD5", accent=None, hauteur=220, largeur=520):
    """Colonnes simples (historique, tranches) : items = [(libellé, valeur)] ; accent = libellé mis en avant."""
    if not items:
        return '<p class="tb-vide">Aucune donnée.</p>'
    g, b, t = 10, 30, 24
    vmax = max(v for _, v in items) or 1
    lg = (largeur - 2 * g) / len(items)
    gid, gid2 = _id("gc"), _id("gc")
    out = _ouvrir(largeur, hauteur, _degrade(gid, couleur, couleur, 1, .55) + _degrade(gid2, "#2B4A7E", "#14294D"))
    out.append(f'<line x1="{g}" x2="{largeur-g}" y1="{hauteur-b}" y2="{hauteur-b}" class="tb-grille"/>')
    for i, (lib, v) in enumerate(items):
        hgt = v / vmax * (hauteur - b - t)
        x = g + i * lg + lg * .18
        fill = f"url(#{gid2})" if lib == accent else f"url(#{gid})"
        out.append(f'<path d="{_barre(x, hauteur - b - hgt, lg * .64, max(hgt, .5), 5)}" fill="{fill}"><title>{e(lib)} : {unite_fmt(v)}</title></path>'
                   f'<text x="{x + lg*.32:.1f}" y="{hauteur-b-hgt-6:.1f}" text-anchor="middle" class="tb-val">{unite_fmt(v)}</text>'
                   f'<text x="{x + lg*.32:.1f}" y="{hauteur-10}" text-anchor="middle" class="tb-axe">{e(lib)}</text>')
    out.append("</svg></div>")
    return "".join(out)


def svg_anneau(items, centre_v, centre_l, fmt, taille=220):
    """Anneau de répartition + légende chiffrée. items = [(libellé, valeur)]."""
    items = [(l, v) for l, v in items if v > 0]
    total = sum(v for _, v in items) or 1
    r, ep, c = 78, 26, taille / 2
    out = [f'<div class="tb-anneau"><svg viewBox="0 0 {taille} {taille}" class="tb-anneau__svg" role="img">']
    a0 = -math.pi / 2
    for i, (lib, v) in enumerate(items):
        a1 = a0 + v / total * 2 * math.pi
        grand = 1 if a1 - a0 > math.pi else 0
        x0, y0 = c + r * math.cos(a0), c + r * math.sin(a0)
        x1, y1 = c + r * math.cos(a1 - .012), c + r * math.sin(a1 - .012)
        coul = PALETTE[i % len(PALETTE)]
        if len(items) == 1:
            out.append(f'<circle cx="{c}" cy="{c}" r="{r}" fill="none" stroke="{coul}" stroke-width="{ep}"/>')
        else:
            out.append(f'<path d="M{x0:.2f},{y0:.2f}A{r},{r} 0 {grand} 1 {x1:.2f},{y1:.2f}" fill="none" stroke="{coul}" stroke-width="{ep}">'
                       f'<title>{e(lib)} : {fmt(v)} ({fr(v / total * 100)} %)</title></path>')
        a0 = a1
    taille_v = 26 if len(str(centre_v)) <= 5 else 19
    out.append(f'<text x="{c}" y="{c+2}" text-anchor="middle" class="tb-anneau__v" style="font-size:{taille_v}px">{centre_v}</text>'
               f'<text x="{c}" y="{c+22}" text-anchor="middle" class="tb-anneau__l">{e(centre_l)}</text></svg><ul class="tb-anneau__leg">')
    for i, (lib, v) in enumerate(items):
        out.append(f'<li><i style="background:{PALETTE[i % len(PALETTE)]}"></i><span>{e(lib)}</span>'
                   f'<b>{fr(v / total * 100)} %</b><small>{fmt(v)}</small></li>')
    out.append("</ul></div>")
    return "".join(out)


def sparkline(vals, couleur="#14294D", largeur=120, hauteur=34, ref=None):
    """Mini-courbe (ref = série de comparaison en pointillé clair)."""
    pts_v = [v for v in vals if v is not None]
    if len(pts_v) < 2:
        return ""
    m = max(pts_v + [x for x in (ref or []) if x is not None]) or 1
    X = lambda i, n: 2 + i / (n - 1) * (largeur - 4)
    Y = lambda v: hauteur - 3 - v / m * (hauteur - 8)
    gid = _id("gs")
    out = [f'<svg class="tb-spark" viewBox="0 0 {largeur} {hauteur}" aria-hidden="true"><defs>{_degrade(gid, couleur, couleur, .25, 0)}</defs>']
    if ref:
        rp = [(X(i, len(ref)), Y(v)) for i, v in enumerate(ref) if v is not None]
        out.append(f'<path d="{_lisse(rp)}" fill="none" stroke="#AED0EC" stroke-width="1.5" stroke-dasharray="3 3"/>')
    p = [(X(i, len(vals)), Y(v)) for i, v in enumerate(vals) if v is not None]
    ch = _lisse(p)
    out.append(f'<path d="{ch}L{p[-1][0]:.1f},{hauteur}L{p[0][0]:.1f},{hauteur}Z" fill="url(#{gid})"/>'
               f'<path d="{ch}" fill="none" stroke="{couleur}" stroke-width="2" stroke-linecap="round"/>'
               f'<circle cx="{p[-1][0]:.1f}" cy="{p[-1][1]:.1f}" r="2.8" fill="{couleur}"/></svg>')
    return "".join(out)


def barres_h(items, unite_fmt, couleur="#14294D", max_val=None, secondaire=None):
    """Barres horizontales en HTML (lisibles sur téléphone). items : [(libellé, valeur, détail)]."""
    if not items:
        return '<p class="tb-vide">Aucune donnée.</p>'
    m = max_val or max(v for _, v, _ in items) or 1
    out = ['<div class="tb-bh">']
    for i, (lib, v, det) in enumerate(items):
        out.append(f'<div class="tb-bh__l"><div class="tb-bh__t"><span class="tb-bh__n">{e(lib)}</span>'
                   f'<span class="tb-bh__v">{unite_fmt(v)}</span></div>'
                   f'<span class="tb-bh__b"><i style="width:{max(1.2, v / m * 100):.1f}%;--c:{couleur}"></i></span>'
                   + (f'<span class="tb-bh__d">{det}</span>' if det else "") + "</div>")
    out.append("</div>")
    return "".join(out)


def legende(items):
    return '<div class="tb-leg">' + "".join(f'<span><i style="background:{c}"></i>{e(n)}</span>' for n, c in items) + "</div>"


def _melange(a, b, t):
    a, b = [int(a[i:i + 2], 16) for i in (1, 3, 5)], [int(b[i:i + 2], 16) for i in (1, 3, 5)]
    return "#" + "".join(f"{round(x + (y - x) * t):02x}" for x, y in zip(a, b))


def chaleur(grille):
    m = max(max(l) for l in grille) or 1
    heures = range(7, 21)
    out = ['<div class="tb-heat-wrap"><table class="tb-heat"><thead><tr><th></th>']
    out += [f"<th>{hr} h</th>" for hr in heures]
    out.append("</tr></thead><tbody>")
    for j, l in enumerate(grille):
        out.append(f"<tr><th>{JOURS[j]}</th>")
        for hr in heures:
            v, a = l[hr], l[hr] / m
            coul = "#F4F7FB" if not v else (_melange("#DCE8F5", "#5B9BD5", a / .5) if a < .5 else _melange("#5B9BD5", "#14294D", (a - .5) / .5))
            out.append(f'<td style="background:{coul};color:{"#fff" if a > .45 else "#1B3A5E"}" title="{JOURS[j]} {hr} h : {v} vols">{v or ""}</td>')
        out.append("</tr>")
    out.append('</tbody></table><div class="tb-heat-leg"><span>moins</span><i></i><span>plus de décollages</span></div></div>')
    return "".join(out)


# ---------------------------------------------------------------------------
#  Rendu HTML
# ---------------------------------------------------------------------------


def kpi(lib, val, det="", etat="", spark="", delta=None):
    chip = ""
    if delta is not None:
        chip = f'<span class="tb-chip tb-chip--{"ok" if delta >= 0 else "ko"}">{"▲" if delta >= 0 else "▼"} {fr(abs(delta) * 100)} %</span>'
    return (f'<div class="tb-kpi {("tb-kpi--" + etat) if etat else ""}"><span class="tb-kpi__l">{e(lib)}</span>'
            f'<span class="tb-kpi__v">{val}{chip}</span><span class="tb-kpi__d">{det}</span>{spark}</div>')


def retenir(points):
    pts = [p for p in points if p]
    if not pts:
        return ""
    return '<div class="tb-retenir"><p class="tb-retenir__t">Ce qu’il faut retenir</p><ul>' + "".join(f"<li>{p}</li>" for p in pts) + "</ul></div>"


def table(entetes, lignes, classes=None):
    classes = classes or [""] * len(entetes)
    out = ['<div class="tb-table-wrap"><table class="tb-table"><thead><tr>']
    out += [f'<th class="{c}">{e(x)}</th>' for x, c in zip(entetes, classes)]
    out.append("</tr></thead><tbody>")
    for l in lignes:
        out.append("<tr>" + "".join(f'<td class="{c}">{x}</td>' for x, c in zip(l, classes)) + "</tr>")
    out.append("</tbody></table></div>")
    return "".join(out)


def jours_txt(n):
    if n < 0:
        return f'<span class="tb-pill tb-pill--ko">expirée depuis {-n} j</span>'
    if n <= 30:
        return f'<span class="tb-pill tb-pill--ko">dans {n} j</span>'
    return f'<span class="tb-pill tb-pill--warn">dans {n} j</span>'


def rendre(A, genere_le):
    an, auj = A["an"], A["aujourdhui"]
    H = A["heures"]
    j_an = auj.timetuple().tm_yday
    sections = []

    # ---------------- Synthèse ----------------
    evol = H["evol"]
    alertes_ko = [a for a in A["alertes_validites"] if a["jours"] < 0]
    mois_h = [A["mois"][an][m] / 60 if m < auj.month else None for m in range(12)]
    mois_h1 = [x / 60 for x in A["mois"][an - 1]]
    s = [kpi(f"Heures de vol {an}", h(H["n"]), f'{an-1} à la même date : {h(H["n1_adate"])}', "", sparkline(mois_h, ref=mois_h1), evol if H["n1_adate"] else None),
         kpi("Projection fin d’année", hh(H["projection"]), f'{an-1} : {hh(H["n1"])} · {an-2} : {hh(H["n2"])}', "", "", (H["projection"] / H["n1"] - 1) if H["n1"] else None),
         kpi("Vols", fr(H["vols_n"]), f'{fr(H["vols_n1_adate"])} à la même date en {an-1}', "", "", (H["vols_n"] / H["vols_n1_adate"] - 1) if H["vols_n1_adate"] else None),
         kpi("Pilotes actifs", fr(A["pilotes_actifs"]), f'{fr(A["pilotes_actifs_n1"])} à la même date en {an-1}', "", "", (A["pilotes_actifs"] / A["pilotes_actifs_n1"] - 1) if A["pilotes_actifs_n1"] else None),
         (kpi("Dû par les pilotes", euros(A["du"]), f'{len(A["debiteurs"])} comptes négatifs', "ko" if A["du"] > 0 else "")
          if A["soldes_fiables"] else
          kpi("Solde des comptes pilotes", euros(next((v for n, v in A["soldes_types"] if "Pilote" in n), 0)), "total OpenFlyers, tous pilotes")),
         kpi("Validités à surveiller", fr(len(A["alertes_validites"])), f'dont {len(alertes_ko)} expirées (pilotes actifs)', "ko" if alertes_ko else "")]
    tend = A["tendance_h_mois"]
    points = [
        f'L’activité est {"en hausse" if evol >= 0 else "en baisse"} de <b>{pct(abs(evol), False)}</b> par rapport à la même date l’an dernier.' if H["n1_adate"] else "",
        f'Au rythme habituel de fin d’année, {an} devrait finir autour de <b>{hh(H["projection"])}</b> de vol.',
        f'Sur les 24 derniers mois, la tendance est de <b>{"+" if tend >= 0 else "−"}{fr(abs(tend), 1)} h par mois</b> (régression linéaire sur les heures mensuelles).',
        f'<b>{pct(A["pareto_20"], False)}</b> des heures sont faites par 20 % des pilotes (indice de Gini {fr(A["gini"], 2)} : '
        + ("activité très concentrée)." if A["gini"] > .5 else "activité plutôt bien répartie)."),
        f'<b>{len(A["vols_hors_validite"])} vol(s) en commandant de bord</b> ont eu lieu après la date limite d’une validité du pilote : à vérifier en priorité.' if A["vols_hors_validite"] else "Aucun vol en commandant de bord après expiration d’une visite médicale ou d’une qualification SEP.",
        f'{len(A["inactifs"])} pilote(s) ayant volé depuis début {an-1} n’ont plus volé depuis plus de 90 jours.' if A["inactifs"] else "",
        f'<b>{fr(A["non_validees"])} vol(s) {an}</b> sont saisis mais pas encore validés dans OpenFlyers (alerte affichée par OpenFlyers au-delà de 30 jours) : à valider pour que la comptabilité soit à jour.' if A.get("non_validees") else "",
    ]
    sections.append(("synthese", "Synthèse",
        f'<div class="tb-kpis">{"".join(s)}</div>' + retenir(points) +
        '<h3 class="tb-h3">Heures cumulées depuis le 1<sup>er</sup> janvier</h3>' +
        svg_cumul([(str(an - 2), "#9AA7B8", A["cumul"][an - 2], 366, "pointille"),
                   (str(an - 1), COULEURS["n1"], A["cumul"][an - 1], 366, "ligne"),
                   (str(an), COULEURS["n"], A["cumul"][an], j_an, "plein")], j_an, H["projection"])))

    # ---------------- Activité ----------------
    mois_n = [A["mois"][an][m] / 60 if m < auj.month else None for m in range(12)]
    cat = sorted(A["categories"].items(), key=lambda x: -x[1])
    hist = A["historique"]
    jours_tot = sum(A["jours"]) or 1
    we = (A["jours"][5] + A["jours"][6]) / jours_tot
    meilleur_mois = max(range(12), key=lambda m: A["mois"][an - 1][m])
    contenu = (
        retenir([
            f'Durée moyenne d’un vol : <b>{h(A["duree_moy"])}</b> (médiane {h(A["duree_med"])}).',
            f'La formation représente <b>{pct(A["part_dc"], False)}</b> des heures (vols en double commande).',
            f'<b>{fr(A["vd"])}</b> vols découverte et initiation cette année, contre {fr(A["vd_n1"])} à la même date en {an-1}.',
            f'<b>{pct(we, False)}</b> des vols ont lieu le week-end ; le mois le plus chargé en {an-1} était {MOIS_LONGS[meilleur_mois]}.',
        ]) +
        '<h3 class="tb-h3">Heures de vol par mois</h3>' +
        svg_mois(mois_n, [x / 60 for x in A["mois"][an - 1]], MOIS, an, en_cours=auj.month - 1) +
        '<div class="tb-2col"><div><h3 class="tb-h3">Nature des vols ' + str(an) + '</h3>' +
        svg_anneau(cat, hh(H["n"]).replace(" h", ""), "heures de vol", lambda v: h(v)) +
        '</div><div><h3 class="tb-h3">Heures par année depuis ' + (str(min(hist)) if hist else "") + '</h3>' +
        svg_colonnes([(str(a), v / 60) for a, v in sorted(hist.items())], lambda v: fr(v), COULEURS["n1"], str(an)) +
        '<p class="tb-note">Année en cours en bleu nuit (au ' + auj.strftime("%d/%m") + ').</p></div></div>' +
        '<h3 class="tb-h3">Quand vole-t-on ? <span class="tb-h3__s">nombre de décollages par jour et heure, ' + f'{an-1} et {an}</span></h3>' + chaleur(A["chaleur"]))
    sections.append(("activite", "Activité", contenu))

    # ---------------- Flotte ----------------
    lignes = []
    for f in A["flotte"]:
        ev = (f["min"] / f["min_n1"] - 1) if f["min_n1"] else None
        lignes.append([f'<b>{e(f["avion"])}</b>', h(f["min"]), h(f["min_n1"]),
                       (f'<span class="tb-pill tb-pill--{"ok" if ev >= 0 else "ko"}">{pct(ev)}</span>' if ev is not None else "—"),
                       fr(f["vols"]), h(f["duree"]), pct(f["taux_jours"], False),
                       sparkline([x if m < auj.month else None for m, x in enumerate(f["mois"])], largeur=110, hauteur=28)])
    rph = "".join(f'<li><b>{e(a)}</b> : {euros(r)} encaissés, soit <b>{euros(x)}</b> par heure de vol</li>' for a, r, x in A["recette_heure"])
    plus = max(A["flotte"], key=lambda f: f["min"]) if A["flotte"] else None
    moins = min((f for f in A["flotte"] if f["min"]), key=lambda f: f["min"], default=None)
    contenu = (
        retenir([
            f'<b>{e(plus["avion"])}</b> est l’avion le plus utilisé ({h(plus["min"])}, {pct(plus["min"] / H["n"], False)} des heures).' if plus and H["n"] else "",
            f'<b>{e(moins["avion"])}</b> vole le moins : {h(moins["min"])}, {pct(moins["taux_jours"], False)} des jours de l’année.' if moins else "",
        ]) +
        table(["Avion", f"Heures {an}", f"{an-1} à date", "Évolution", "Vols", "Durée moy.", "Jours de vol", "Heures par mois"],
              lignes, ["", "num", "num", "", "num", "num", "num", ""]) +
        '<div class="tb-2col"><div><h3 class="tb-h3">Répartition des heures ' + str(an) + '</h3>' +
        svg_anneau([(f["avion"], f["min"]) for f in A["flotte"]], hh(H["n"]).replace(" h", ""), "heures de vol", lambda v: h(v)) +
        '</div><div><h3 class="tb-h3">Recette par heure de vol</h3>' + (f'<ul class="tb-liste">{rph}</ul>' if rph else '<p class="tb-vide">Pas de compte « heures de vol » par avion.</p>') +
        ('<h3 class="tb-h3">Heures cellule</h3><ul class="tb-liste">' + "".join(f"<li><b>{e(n)}</b> : {hh(minutes(v))}</li>" for n, v in A["cellule"] if v) + "</ul>" if A["cellule"] else "") +
        "</div></div>")
    sections.append(("flotte", "Flotte", contenu))

    # ---------------- Pilotes et formation ----------------
    el = []
    for x in A["eleves"]:
        jours = (auj - x["dernier"].date()).days if x["dernier"] else None
        etat = ('<span class="tb-pill tb-pill--ko">' + (f"{jours} j sans vol" if jours is not None else "aucun vol") + "</span>") if jours is None or jours > 30 else f'<span class="tb-pill tb-pill--ok">il y a {jours} j</span>'
        el.append([e(x["nom"]), h(x["dc"]), h(x["solo"]), etat])
    inact = [[e(n), d0.strftime("%d/%m/%Y"), fr((auj - d0.date()).days) + " j"] for n, d0 in A["inactifs"][:25]]
    contenu = (
        retenir([
            f'Un pilote actif vole en moyenne <b>{h(A["heures_moy_pilote"])}</b> par an à date (médiane {h(A["heures_med_pilote"])}) : la moyenne est tirée par quelques gros volants.' if A["heures_moy_pilote"] else "",
            f'{sum(1 for x in A["eleves"] if not x["dernier"] or (auj - x["dernier"].date()).days > 30)} élève(s) n’ont pas volé depuis plus de 30 jours : un rythme irrégulier allonge la formation.' if A["eleves"] else "",
            f'{len(A["inactifs"])} pilote(s) sans vol depuis plus de 90 jours : à recontacter avant la prochaine cotisation.' if A["inactifs"] else "",
        ]) +
        '<div class="tb-2col"><div><h3 class="tb-h3">Pilotes par volume d’heures ' + str(an) + '</h3>' +
        svg_colonnes([(lib, n) for lib, n in A["tranches"]], lambda v: fr(v), COULEURS["n1"]) +
        '<p class="tb-note">Nombre de pilotes selon leurs heures de vol depuis le 1er janvier.</p>' +
        '</div><div><h3 class="tb-h3">Heures d’instruction par instructeur</h3>' +
        barres_h([(n, v, "") for n, v in A["instructeurs"][:8]], lambda v: h(v), COULEURS["or"]) + "</div></div>" +
        '<h3 class="tb-h3">Suivi des élèves</h3>' + (table(["Élève", "Double commande", "Solo", "Dernier vol"], el, ["", "num", "num", ""]) if el else '<p class="tb-vide">Aucun élève identifié.</p>') +
        '<h3 class="tb-h3">Pilotes sans vol depuis plus de 90 jours</h3>' + (table(["Pilote", "Dernier vol", "Depuis"], inact, ["", "num", "num"]) if inact else '<p class="tb-vide">Aucun.</p>'))
    sections.append(("pilotes", "Pilotes et formation", contenu))

    # ---------------- Validités et sécurité ----------------
    av = [[e(a["nom"]), e(a["type"]), a["limite"].strftime("%d/%m/%Y"), jours_txt(a["jours"])] for a in A["alertes_validites"]]
    hv = [[e(x["nom"]), x["date"].strftime("%d/%m/%Y"), e(x["avion"]), e(x["type"]), x["limite"].strftime("%d/%m/%Y")] for x in A["vols_hors_validite"][:30]]
    er = [[e(x["nom"]), fr(x["att"])] for x in A["experience_recente"]]
    contenu = (
        retenir([
            f'<b>{len(A["vols_hors_validite"])} vol(s)</b> en commandant de bord après la date limite d’une visite médicale ou d’une qualification SEP enregistrée dans OpenFlyers. Soit la validité n’a pas été mise à jour, soit le vol n’était pas couvert.' if A["vols_hors_validite"] else "Aucun vol en commandant de bord après expiration d’une validité enregistrée.",
            f'{len(A["experience_recente"])} pilote(s) ont déjà emporté des passagers cette année mais ont fait moins de 3 atterrissages en 90 jours : ils ne peuvent plus emporter de passagers sans vol de remise à niveau.' if A["experience_recente"] else "",
        ]) +
        '<h3 class="tb-h3">Validités à surveiller <span class="tb-h3__s">pilotes ayant volé dans les 12 derniers mois · visite médicale et SEP : expirées ou dans les 60 jours ; licence et cotisation : seulement une fois expirées</span></h3>' +
        (table(["Pilote", "Validité", "Limite", "État"], av, ["", "", "num", ""]) if av else '<p class="tb-vide">Rien à signaler.</p>') +
        '<h3 class="tb-h3">Vols en commandant de bord après la date limite</h3>' +
        (table(["Pilote", "Date du vol", "Avion", "Validité", "Limite"], hv, ["", "num", "", "", "num"]) if hv else '<p class="tb-vide">Aucun.</p>') +
        '<h3 class="tb-h3">Expérience récente insuffisante pour emporter des passagers</h3>' +
        (table(["Pilote", "Atterrissages en 90 j"], er, ["", "num"]) if er else '<p class="tb-vide">Aucun.</p>'))
    sections.append(("securite", "Validités et sécurité", contenu))

    # ---------------- Finances ----------------
    rec_tot = sum(sum(v) for _, v in A["recettes"])
    # Deux rapports OpenFlyers donnent le solde global des pilotes : 130 (compte par compte) et 144 (par type).
    somme_130 = sum(c["solde"] for c in A["comptes_pilotes"])
    total_144 = next((v for n, v in A["soldes_types"] if "Pilote" in n), None)
    ecart_txt = (f'Solde global des comptes pilotes : <b>{euros(somme_130, 2)}</b> d’après le détail compte par compte, '
                 f'mais <b>{euros(total_144, 2)}</b> d’après le récapitulatif par type de compte d’OpenFlyers. '
                 f'L’écart de {euros(abs(somme_130 - total_144), 2)} vient d’OpenFlyers (écritures non validées ?) : à vérifier par le trésorier.'
                 if total_144 is not None and abs(somme_130 - total_144) > 1 else "")
    # Produits liés au vol seulement (heures, instruction, découverte, baptêmes, packs), hors cotisations, bar, boutique…
    rec_vol = sum(sum(v) for n, v in A["recettes"] if re.search(r"VOL|BAPTEME|DECOUVERTE|PACKS FORMATION", n.upper()))
    deb = [[e(c["nom"]), f'<span class="tb-neg">{euros(c["solde"], 2)}</span>'] for c in A["debiteurs"][:15]]
    if len(A["debiteurs"]) > 15:
        reste = A["debiteurs"][15:]
        deb.append([f'<i>et {len(reste)} autres comptes</i>', f'<span class="tb-neg">{euros(sum(c["solde"] for c in reste), 2)}</span>'])
    mois_rec = [sum(v[m] for _, v in A["recettes"]) for m in range(12)]
    contenu = (
        '<div class="tb-kpis">' +
        ((kpi("Dû par les pilotes", euros(A["du"]), f'{len(A["debiteurs"])} comptes négatifs', "ko" if A["du"] else "") +
          kpi("Avances des pilotes", euros(A["avances"]), "soldes positifs, déjà encaissés"))
         if A["soldes_fiables"] else
         kpi("Solde des comptes pilotes", euros(total_144 or 0, 2), "total OpenFlyers, tous pilotes")) +
        kpi(f"Produits {an}", euros(rec_tot), "comptes de produits, toutes catégories") +
        kpi("Recette vol par heure", euros(rec_vol / (H["n"] / 60)) if H["n"] else "—", "produits des vols ÷ heures de vol") + "</div>" +
        retenir([
            f'Les 5 plus gros débiteurs cumulent <b>{euros(-sum(c["solde"] for c in A["debiteurs"][:5]))}</b>, soit {pct(-sum(c["solde"] for c in A["debiteurs"][:5]) / A["du"], False)} du total dû.' if A["du"] else "",
            "" if A["soldes_fiables"] else "Les soldes pilote par pilote ne sont pas encore affichés : le rapport comptable d’OpenFlyers utilisé jusqu’ici ne correspondait pas à l’écran Utilisateurs. Ils reviendront avec le rapport personnalisé « soldes pilotes ».",
            f'Premier moyen de paiement : <b>{e(A["encaissements"][0][0])}</b> ({pct(A["encaissements"][0][1] / (sum(x[1] for x in A["encaissements"]) or 1), False)} des encaissements).' if A["encaissements"] else "",
        ]) +
        '<h3 class="tb-h3">Produits par mois</h3>' +
        svg_mois([x if m < auj.month else None for m, x in enumerate(mois_rec)], None, MOIS, an, "€", en_cours=auj.month - 1) +
        '<div class="tb-2col"><div><h3 class="tb-h3">Produits par catégorie</h3>' +
        svg_anneau([(n, sum(v)) for n, v in A["recettes"][:6]] + ([("Autres", sum(sum(v) for _, v in A["recettes"][6:]))] if len(A["recettes"]) > 6 else []),
                   _court(rec_tot) + " €", "produits", lambda v: euros(v)) +
        '</div><div><h3 class="tb-h3">Encaissements par moyen de paiement</h3>' +
        barres_h([(n, t, "") for n, t, _ in A["encaissements"]], lambda v: euros(v), COULEURS["n1"]) + "</div></div>" +
        (('<h3 class="tb-h3">Comptes pilotes négatifs</h3>' + (table(["Pilote", "Solde"], deb, ["", "num"]) if deb else '<p class="tb-vide">Aucun.</p>')) if A["soldes_fiables"] else "") +
        ('<h3 class="tb-h3">Soldes par type de compte</h3>' + table(["Type de compte", "Solde"], [[e(n), euros(v, 2)] for n, v in A["soldes_types"]], ["", "num"]) if A["soldes_types"] else ""))
    sections.append(("finances", "Finances", contenu))

    # ---------------- Planning (rapport personnalisé « réservations à venir ») ----------------
    rf = A["reservations_futures"]
    if rf:
        occ = collections.Counter()
        for r in rf:
            occ[r["avion"]] += min(r["minutes"], 10 * 60) / 60
        lignes = [[JOURS[r["debut"].weekday()] + " " + r["debut"].strftime("%d/%m"), r["debut"].strftime("%H:%M"),
                   (r["fin"].strftime("%H:%M") if r["fin"] else "—"), f'<b>{e(r["avion"])}</b>', e(r["gauche"]), e(r["droite"]) or "—", e(r["types"])]
                  for r in rf[:80]]
        contenu = (
            '<div class="tb-kpis">' + kpi("Réservations à venir", fr(len(rf)), "30 prochains jours") +
            kpi("Heures réservées", hh(sum(r["minutes"] for r in rf)), "30 prochains jours") + "</div>" +
            '<h3 class="tb-h3">Taux de réservation par avion, 30 prochains jours</h3>' +
            barres_h([(a, o / (30 * 10), f"{fr(o)} h réservées") for a, o in occ.most_common()], lambda v: pct(v, False), COULEURS["or"], 1) +
            '<p class="tb-note">Heures réservées rapportées à 10 h de vol possibles par jour (ordre de grandeur).</p>' +
            '<h3 class="tb-h3">Réservations</h3>' +
            table(["Jour", "Début", "Fin", "Avion", "Pilote", "Instructeur", "Type"], lignes, ["", "num", "num", "", "", "", ""]))
        sections.append(("planning", "Planning", contenu))

    # ---------------- Membres et terrains ----------------
    ages = A["ages"]
    tr_ages = [("< 25 ans", 0, 25), ("25 – 40", 25, 40), ("40 – 55", 40, 55), ("55 – 70", 55, 70), ("≥ 70", 70, 200)]
    contenu = (
        '<div class="tb-kpis">' +
        kpi("Membres actifs", fr(A["membres_total"]), "cotisation à jour ou vol dans les 12 derniers mois") +
        kpi("Cotisation à jour", fr(A["cotisants"]), "cotisation annuelle non expirée") +
        kpi("Âge moyen", f'{fr(statistics.mean(ages), 0)} ans' if ages else "—", f'médiane {fr(statistics.median(ages), 0)} ans' if ages else "") +
        kpi("Femmes", pct(A["sexes"].get("F", 0) / (sum(A["sexes"].values()) or 1), False), f'{fr(A["sexes"].get("F", 0))} membres') +
        kpi("Mouvements à Saumur", fr(A["mouvements_base"] or A["atterrissages_base"]), f"décollages et atterrissages depuis le 1er janvier {an}") +
        kpi("Terrains visités", fr(A["nb_terrains"]), f"en {an}") + "</div>" +
        '<div class="tb-2col"><div><h3 class="tb-h3">Âge des membres</h3>' +
        svg_colonnes([(lib, sum(1 for a in ages if lo <= a < hi)) for lib, lo, hi in tr_ages], lambda v: fr(v), COULEURS["n1"]) +
        '<h3 class="tb-h3">Départements de résidence</h3>' +
        barres_h([(dpt, n, "") for dpt, n in A["departements"]], lambda v: f"{fr(v)}", COULEURS["n2"]) +
        '</div><div><h3 class="tb-h3">Destinations les plus fréquentes ' + str(an) + '</h3>' +
        barres_h([(f"{c} {nom}".strip(), n, "") for c, nom, n in A["destinations"]], lambda v: f"{fr(v)} vols", COULEURS["or"]) +
        "</div></div>")
    sections.append(("membres", "Membres et terrains", contenu))

    nav = "".join(f'<button type="button" class="tb-onglet" data-cible="{i}" aria-selected="{"true" if k == 0 else "false"}">{e(t)}</button>'
                  for k, (i, t, _) in enumerate(sections))
    corps = "".join(f'<section class="tb-panneau" id="tb-{i}" {"" if k == 0 else "hidden"}><h2 class="tb-h2">{e(t)}</h2>{c}</section>'
                    for k, (i, t, c) in enumerate(sections))
    return (STYLE + f'<div class="tb"><div class="tb-maj">Données OpenFlyers du {genere_le:%d/%m/%Y à %H:%M}, mises à jour plusieurs fois par jour.</div>'
            f'<nav class="tb-onglets" aria-label="Rubriques">{nav}</nav>{corps}</div>' + SCRIPT)


STYLE = """<style>
.tb{--tb-ok:#1D7A55;--tb-ok-f:#E3F3EA;--tb-ko:#B0342B;--tb-ko-f:#FCEAE8;--tb-warn:#8A5A00;--tb-warn-f:#FBF0D9;--tb-ombre:0 1px 2px rgba(20,41,77,.06),0 8px 24px -12px rgba(20,41,77,.18)}
.tb-maj{font-size:.82rem;color:var(--gris-500);margin-bottom:1rem}
.tb-onglets{display:flex;gap:.35rem;flex-wrap:wrap;border-bottom:1px solid var(--gris-200);margin-bottom:1.75rem}
.tb-onglet{appearance:none;border:0;background:none;font:inherit;font-size:.95rem;color:var(--gris-700);padding:.7rem .9rem;cursor:pointer;border-bottom:3px solid transparent;margin-bottom:-1px}
.tb-onglet:hover{color:var(--bleu-encre)}
.tb-onglet[aria-selected=true]{color:var(--bleu-encre);border-bottom-color:var(--or);font-weight:600}
.tb-h2{font-size:clamp(1.4rem,2.4vw,1.9rem);margin:0 0 1.25rem}
.tb-h2::after{content:"";display:block;width:40px;height:3px;background:var(--or);margin-top:.8rem}
.tb-h3{font-size:1.05rem;font-weight:600;margin:2.25rem 0 .9rem;color:var(--bleu-encre)}
.tb-h3__s{font-weight:400;font-size:.85rem;color:var(--gris-500)}
.tb-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:.9rem;margin-bottom:1.5rem}
.tb-kpi{position:relative;background:#fff;border:1px solid var(--gris-200);border-radius:10px;box-shadow:var(--tb-ombre);padding:1.05rem 1.15rem 1rem;display:flex;flex-direction:column;gap:.25rem;min-width:0;overflow:hidden}
.tb-kpi::before{content:"";position:absolute;inset:0 0 auto 0;height:3px;background:linear-gradient(90deg,var(--bleu-nuit),var(--ciel))}
.tb-kpi--ok::before{background:linear-gradient(90deg,#1D7A55,#5FC59A)}.tb-kpi--ko::before{background:linear-gradient(90deg,#B0342B,#E8877E)}
.tb-kpi__l{font-size:.7rem;letter-spacing:.11em;text-transform:uppercase;font-weight:600;color:var(--gris-500)}
.tb-kpi__v{display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;font-size:1.75rem;line-height:1.15;color:var(--bleu-encre);font-variant-numeric:tabular-nums}
.tb-kpi--ko .tb-kpi__v{color:var(--tb-ko)}
.tb-kpi__d{font-size:.8rem;color:var(--gris-700)}
.tb-chip{font-size:.74rem;font-weight:700;padding:.15rem .5rem;border-radius:999px;line-height:1.3;letter-spacing:.01em}
.tb-chip--ok{background:var(--tb-ok-f);color:var(--tb-ok)}.tb-chip--ko{background:var(--tb-ko-f);color:var(--tb-ko)}
.tb-spark{display:block;width:100%;height:34px;margin-top:.45rem}
.tb-table .tb-spark{width:110px;height:28px;margin:0}
.tb-retenir{background:linear-gradient(135deg,#F7F2E4,#EFF4F9);border:1px solid #E9DFC3;border-radius:10px;padding:1.05rem 1.25rem;margin:0 0 1.5rem}
.tb-retenir__t{font-size:.72rem;letter-spacing:.12em;text-transform:uppercase;font-weight:700;color:var(--or-fonce);margin:0 0 .55rem}
.tb-retenir ul{margin:0;padding-left:1.1rem;display:grid;gap:.4rem}.tb-retenir li{font-size:.95rem}
.tb-retenir li::marker{color:var(--or)}
.tb-graph{overflow-x:auto;background:#fff;border:1px solid var(--gris-200);border-radius:10px;box-shadow:var(--tb-ombre);padding:.9rem .9rem .4rem}
.tb-svg{width:100%;min-width:560px;height:auto;display:block;font-family:inherit}
.tb-grille{stroke:#E6ECF3;stroke-width:1}.tb-axe{font-size:11px;fill:#8291A6}
.tb-val{font-size:10.5px;font-weight:700;fill:#1B3A5E}
.tb-ev{font-size:10px;font-weight:700}.tb-ev--ok{fill:#1D7A55}.tb-ev--ko{fill:#B0342B}
.tb-fin{font-size:12px;font-weight:700}.tb-fin-v{font-size:11px;fill:#4C596B}
.tb-badge{font-size:10px;font-weight:700;fill:#fff}
.tb-leg{display:flex;flex-wrap:wrap;gap:1rem;font-size:.8rem;color:var(--gris-700);margin:.6rem 0 0}
.tb-leg i{display:inline-block;width:12px;height:12px;border-radius:3px;margin-right:.4rem;vertical-align:-1px}
.tb-2col{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:2rem}
.tb-anneau{display:flex;align-items:center;gap:1.25rem;flex-wrap:wrap;background:#fff;border:1px solid var(--gris-200);border-radius:10px;box-shadow:var(--tb-ombre);padding:1rem}
.tb-anneau__svg{width:190px;height:190px;flex:0 0 auto}
.tb-anneau__v{font-size:26px;font-weight:600;fill:#1B3A5E}.tb-anneau__l{font-size:11px;fill:#78859A}
.tb-anneau__leg{list-style:none;margin:0;padding:0;display:grid;gap:.45rem;flex:1;min-width:200px}
.tb-anneau__leg li{display:grid;grid-template-columns:12px minmax(0,1fr) auto;gap:.2rem .6rem;align-items:center;font-size:.86rem}
.tb-anneau__leg i{width:12px;height:12px;border-radius:3px}
.tb-anneau__leg span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tb-anneau__leg b{font-variant-numeric:tabular-nums;color:var(--bleu-encre)}
.tb-anneau__leg small{grid-column:2/4;color:var(--gris-500);font-size:.75rem;margin-top:-.2rem}
.tb-bh{display:grid;gap:.7rem}
.tb-bh__t{display:flex;justify-content:space-between;gap:.75rem;font-size:.88rem;margin-bottom:.25rem}
.tb-bh__n{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--encre)}
.tb-bh__v{font-variant-numeric:tabular-nums;color:var(--bleu-encre);font-weight:700;white-space:nowrap}
.tb-bh__b{display:block;height:10px;background:#EEF2F7;border-radius:999px;overflow:hidden}
.tb-bh__b i{display:block;height:100%;border-radius:999px;background:linear-gradient(90deg,color-mix(in srgb,var(--c) 70%,#fff),var(--c))}
.tb-bh__d{display:block;font-size:.76rem;color:var(--gris-500);margin-top:.2rem}
.tb-table-wrap{overflow-x:auto;border:1px solid var(--gris-200);border-radius:10px;box-shadow:var(--tb-ombre);background:#fff}
.tb-table{border-collapse:collapse;width:100%;font-size:.88rem}
.tb-table th{text-align:left;font-size:.7rem;letter-spacing:.1em;text-transform:uppercase;color:var(--gris-500);font-weight:600;padding:.7rem .85rem;background:#F6F8FB;white-space:nowrap}
.tb-table td{padding:.6rem .85rem;border-top:1px solid #EDF1F6;white-space:nowrap;vertical-align:middle}
.tb-table tbody tr:hover td{background:#FAFBFD}
.tb-table .num{text-align:right;font-variant-numeric:tabular-nums}
.tb-pill{display:inline-block;font-size:.75rem;font-weight:600;padding:.12rem .55rem;border-radius:999px}
.tb-pill--ok{background:var(--tb-ok-f);color:var(--tb-ok)}.tb-pill--ko{background:var(--tb-ko-f);color:var(--tb-ko)}.tb-pill--warn{background:var(--tb-warn-f);color:var(--tb-warn)}
.tb-neg{color:var(--tb-ko);font-weight:600}
.tb-heat-wrap{overflow-x:auto;background:#fff;border:1px solid var(--gris-200);border-radius:10px;box-shadow:var(--tb-ombre);padding:.8rem}
.tb-heat{border-collapse:separate;border-spacing:3px;font-size:.72rem;width:auto;min-width:0}
.tb-heat th{font-weight:500;color:var(--gris-500);padding:2px 6px;background:none;text-transform:none;letter-spacing:0;font-size:.72rem;width:auto;text-align:right}
.tb-heat td{width:2.35rem;height:1.8rem;text-align:center;border-radius:6px;font-variant-numeric:tabular-nums;font-weight:600}
.tb-heat-leg{display:flex;align-items:center;gap:.5rem;font-size:.75rem;color:var(--gris-500);margin:.6rem 0 0 .3rem}
.tb-heat-leg i{display:inline-block;width:120px;height:8px;border-radius:999px;background:linear-gradient(90deg,#DCE8F5,#5B9BD5,#14294D)}
.tb-liste{margin:0;padding-left:1.1rem;display:grid;gap:.35rem;font-size:.92rem}
.tb-note,.tb-vide{font-size:.82rem;color:var(--gris-500);margin:.5rem 0 0}
@media (max-width:760px){.tb-2col{grid-template-columns:minmax(0,1fr)}.tb-kpi__v{font-size:1.5rem}.tb-anneau__svg{width:160px;height:160px}}
</style>"""

SCRIPT = """<script>
(function(){var b=document.querySelectorAll('.tb-onglet');b.forEach(function(x){x.addEventListener('click',function(){
b.forEach(function(y){y.setAttribute('aria-selected',y===x?'true':'false');document.getElementById('tb-'+y.dataset.cible).hidden=y!==x;});
try{history.replaceState(null,'','#'+x.dataset.cible);}catch(e){}});});
var h=location.hash.slice(1);if(h){var c=document.querySelector('.tb-onglet[data-cible="'+h+'"]');if(c)c.click();}})();
</script>"""


# ---------------------------------------------------------------------------
#  Dépôt
# ---------------------------------------------------------------------------


def deposer(contenu):
    from deploy_ci import connecter, existe, rendre_dossier
    cibles = [p for p in (os.environ.get("DEPLOY_PATH_PROD", ""), os.environ.get("DEPLOY_PATH", "")) if p.strip()]
    if not cibles:
        sys.exit("DEPLOY_PATH_PROD / DEPLOY_PATH vides : rien à déposer.")
    t, sftp = connecter()
    try:
        for c in cibles:
            dossier = f"{c.rstrip('/')}/{DOSSIER_DISTANT}"
            if not existe(sftp, c.rstrip("/")):
                print(f"  {c} : dossier du site introuvable, ignoré")
                continue
            rendre_dossier(sftp, dossier)
            with sftp.open(f"{dossier}/.htaccess", "w") as f:
                f.write("# Données OpenFlyers : jamais servies directement.\nRequire all denied\n")
            # Écriture puis renommage : la page ne lit jamais un fichier à moitié écrit.
            with sftp.open(f"{dossier}/{FICHIER}.tmp", "w") as f:
                f.write(contenu)
            if existe(sftp, f"{dossier}/{FICHIER}"):
                sftp.remove(f"{dossier}/{FICHIER}")
            sftp.rename(f"{dossier}/{FICHIER}.tmp", f"{dossier}/{FICHIER}")
            print(f"  déposé : {dossier}/{FICHIER} ({len(contenu) // 1024} Ko)")
    finally:
        sftp.close()
        t.close()


# ---------------------------------------------------------------------------
#  Contrôle : nos chiffres face aux totaux calculés par OpenFlyers
#  (totaux seulement, aucun nom ni montant individuel n'est affiché)
# ---------------------------------------------------------------------------


def controler(aujourdhui):
    from openflyers_api import OpenFlyers
    of = OpenFlyers()
    an = aujourdhui.year
    base = {"year": an, "startDate": f"{an}-01-01", "endDate": aujourdhui.isoformat(),
            "date": aujourdhui.isoformat(), "month": aujourdhui.month, "numberMonth": 12, "accountingId": 1}
    d = collecter(aujourdhui)
    A = analyser(d, aujourdhui)
    ref = {}
    for cle, num in [("h_mois", 49), ("h_annees", 56), ("h_avion", 108), ("h_avion2", 21), ("h_pilote", 50),
                     ("mvt", 121), ("emails", 156), ("echeances", 152)]:
        try:
            ref[cle] = of.rapport(num, base)
        except RuntimeError as ex:
            ref[cle] = []
            print(f"  réf {cle} : {ex}")
    L = []

    def ligne(lib, nous, eux, note=""):
        L.append(f"| {lib} | {nous} | {eux} | {note} |")

    H = A["heures"]
    ligne(f"Heures {an} (rapport 95)", h(H["n"]), h(sum(minutes(r.get('Total')) for r in ref["h_mois"])), "réf : rapport 49 heures par mois")
    for r in ref["h_annees"]:
        if (r.get("TYPE") or "").strip() == "Monthly":
            a = int(nombre(r.get("YEAR")))
            nous = {an: H["n"], an - 1: H["n1"], an - 2: H["n2"]}.get(a)
            hist = A["historique"].get(a)
            ligne(f"Heures {a}", (h(nous) if nous is not None else "—") + f" · rapport 62 : {h(hist) if hist else '—'}",
                  h(minutes(r.get("Total"))), "réf : rapport 56")
    for f_ in A["flotte"]:
        r = next((x for x in ref["h_avion"] if (x.get("Nom de la ressource") or "").strip() == f_["avion"]), None)
        r2 = next((x for x in ref["h_avion2"] if (x.get("Immat") or "").strip() == f_["avion"]), None)
        ligne(f"Heures {f_['avion']}", h(f_["min"]), f"{(r or {}).get('Totaux', '—')} · {(r2 or {}).get('Total', '—')}", "réf : rapports 108 · 21")
    pers = {cle_nom(x.get("Person")) for x in ref["h_pilote"]}
    ligne("Pilotes ayant volé (place gauche)", fr(A["pilotes_actifs"]), fr(len(pers)), "réf : rapport 50 (personnes distinctes)")
    tot50 = sum(minutes(x.get("Total")) for x in ref["h_pilote"])
    ligne("Heures par pilote, total", "—", h(tot50), "rapport 50 (compte chaque personne à bord ?)")
    pil = next((v for n, v in A["soldes_types"] if "Pilote" in n), None)
    somme = sum(c["solde"] for c in A["comptes_pilotes"])
    v411 = sum(nombre(r.get("Credit")) - nombre(r.get("Debit")) for r in d["comptes"] if (r.get("Code_comptable") or "").startswith("411"))
    ligne("Variante : tous les comptes 411", euros(v411, 2), "", "")
    ligne("Solde comptes pilotes", euros(somme, 2) + f" ({len(A['comptes_pilotes'])} comptes)", euros(pil, 2) if pil is not None else "—", "réf : rapport 144")
    ligne("Dû / avances", f"{euros(A['du'])} / {euros(A['avances'])}", "—", "")
    ligne("Membres actifs", fr(A["membres_total"]), f"{len(ref['emails'])} e-mails (rapport 156)", "")
    ligne("Cotisation à jour", fr(A["cotisants"]), "—", "")
    ligne("Échéances de validité (rapport 152)", fr(len(A["alertes_validites"])) + " alertes ≤ 60 j", fr(len(ref["echeances"])) + " lignes", "")
    mv = ref["mvt"][0] if ref["mvt"] else {}
    ligne("Mouvements à Saumur", fr(A["mouvements_base"]), str(list(mv.values())[:1]), "réf : rapport 121")
    ligne("Vols non validés (année)", fr(A["non_validees"]), "", "")
    ligne("Historique (rapport 56)", ", ".join(f"{a}:{hh(v)}" for a, v in A["historique"].items()), "", "")
    ligne("Réservations à venir (30 j)", fr(len(A["reservations"])), "", "")

    # Contrôles internes du rapport 95
    vn = vols(d["vols_n"])
    nuls = sum(1 for v in vn if v["min"] <= 0)
    hors = sum(1 for v in vn if v["date"].year != an)
    doublons = len(vn) - len({(v["date"], v["avion"]) for v in vn})
    longs = sum(1 for v in vn if v["min"] > 8 * 60)
    ligne("Vols 95 : durée nulle / hors année / doublons / > 8 h", f"{nuls} / {hors} / {doublons} / {longs}", "—", "")
    dc_sans = sum(1 for v in vn if v["dc"] and not v["droite"])
    ligne("Vols DC sans place droite", fr(dc_sans), "—", "")
    # Activités 62 : validées ou non, par année
    par_an = collections.Counter()
    nonval = collections.Counter()
    for r in d["activites"]:
        dd = date_fr(r.get("start_date"))
        if dd:
            par_an[dd.year] += 1
            if (r.get("validated") or "").strip() == "0":
                nonval[dd.year] += 1
    ligne("Activités 62 non validées par année", ", ".join(f"{a}:{n}" for a, n in sorted(nonval.items())) or "0", "", "")
    # Réservations
    rs = [(date_fr(r.get("Start date")), nombre(r.get("booking duration"))) for r in d["reservations"]]
    rs = [x for x in rs if x[0]]
    if rs:
        ligne("Réservations 110 : période", f"{min(x[0] for x in rs):%d/%m/%Y} → {max(x[0] for x in rs):%d/%m/%Y}",
              f"durées : min {min(x[1] for x in rs)} · méd {statistics.median([x[1] for x in rs])} · max {max(x[1] for x in rs)}", "unité ?")
    # Comptes 130 : formes des codes comptables des comptes « pilotes »
    codes = collections.Counter((r.get("Code_comptable") or "")[:3] for r in d["comptes"] if re.search(r"\(.+\)", r.get("Nom") or ""))
    ligne("Codes comptables des comptes « Nom (login) »", ", ".join(f"{c}…×{n}" for c, n in codes.most_common(6)), "", "")
    codes_tous = collections.Counter((r.get("Code_comptable") or "")[:3] for r in d["comptes"])
    ligne("Codes comptables, tous comptes", ", ".join(f"{c}…×{n}" for c, n in codes_tous.most_common(10)), "", "")
    # Recettes 131 : total
    ligne("Produits 131, total", euros(sum(sum(v) for _, v in A["recettes"])), "", f"{len(A['recettes'])} comptes non nuls")
    ligne("Encaissements 132, total", euros(sum(x[1] for x in A["encaissements"])), "", "")

    # Recherche d'un solde connu (fourni par le trésorier, écran Utilisateurs d'OpenFlyers) :
    # quelles valeurs de paramètres du rapport 130 le redonnent ? On n'affiche que les paramètres.
    cible = os.environ.get("OF_SOLDE_CIBLE", "").replace(",", ".").strip()
    if cible:
        cible = float(cible)
        for acc in range(1, 7):
            for fin in (aujourdhui.isoformat(), f"{an}-12-31", f"{an + 1}-12-31"):
                try:
                    rows = of.rapport(130, dict(base, accountingId=acc, endDate=fin))
                except RuntimeError as ex:
                    ligne(f"130 accountingId={acc} endDate={fin}", str(ex), "", "")
                    continue
                soldes = [nombre(r.get("Credit")) - nombre(r.get("Debit")) for r in rows
                          if (r.get("Code_comptable") or "").startswith("411")]
                trouve = any(abs(x - cible) < 0.01 for x in soldes)
                ligne(f"130 accountingId={acc} endDate={fin}", f"{len(rows)} lignes, 411 : {euros(sum(soldes), 2)}",
                      "SOLDE CIBLE TROUVÉ" if trouve else "non", "")
        for acc in range(1, 7):
            try:
                rows = of.rapport(144, dict(base, accountingId=acc))
                pil = next((nombre(r.get("Solde")) for r in rows if "Pilote" in (r.get("Type de compte") or "")), None)
                ligne(f"144 accountingId={acc}", euros(pil, 2) if pil is not None else "—", "", "")
            except RuntimeError as ex:
                ligne(f"144 accountingId={acc}", str(ex), "", "")

    texte = "\n".join(["# Contrôle des données OpenFlyers", "", "| Indicateur | Tableau de bord | Référence OpenFlyers | Note |", "|---|---|---|---|"] + L)
    resume = os.environ.get("GITHUB_STEP_SUMMARY")
    if resume:
        with open(resume, "a", encoding="utf-8") as f:
            f.write(texte)
    print(texte)


def main():
    paris = ZoneInfo("Europe/Paris")
    maintenant = dt.datetime.now(paris)
    aujourdhui = maintenant.date()
    if "--local" in sys.argv:
        with open(sys.argv[sys.argv.index("--local") + 1], encoding="utf-8") as f:
            donnees = json.load(f)
        if "aujourdhui" in donnees:
            aujourdhui = dt.date.fromisoformat(donnees["aujourdhui"])
        A = analyser(donnees, aujourdhui)
        with open(FICHIER, "w", encoding="utf-8") as f:
            f.write(rendre(A, maintenant))
        print(f"écrit : {FICHIER}")
        return
    if "--controle" in sys.argv:
        controler(aujourdhui)
        return
    print("Lecture de l'API OpenFlyers")
    donnees = collecter(aujourdhui)
    A = analyser(donnees, aujourdhui)
    contenu = rendre(A, maintenant)
    print("Dépôt sur le serveur")
    deposer(contenu)


if __name__ == "__main__":
    main()
