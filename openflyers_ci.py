"""
Inventaire de ce que l'API OpenFlyers du club laisse lire.

Appelé par .github/workflows/openflyers-inventaire.yml (lancement manuel).
Pour chaque rapport demandé (bibliothèque OpenFlyers et rapports
personnalisés du club), le script note s'il répond, ses colonnes et son
nombre de lignes. Il n'écrit JAMAIS le contenu des lignes : ni nom de
membre, ni montant ne sortent dans les journaux ou le résumé.

L'API est en lecture seule : ce script ne modifie rien dans OpenFlyers.

Authentification (doc « API OpenFlyers ») : client OAuth2 « Client
Credentials », certificat client mTLS (auth) sur chaque appel, et requêtes
signées (en-têtes Digest + Signature, rsa-sha256) avec le certificat de
signature.

Variables d'environnement (secrets GitHub) :
    OF_PLATEFORME     nom de la plateforme (ex. aeroclub-saumur)
    OF_CLIENT_ID, OF_CLIENT_SECRET
    OF_AUTH_CERT, OF_AUTH_KEY     certificat et clé mTLS (PEM)
    OF_SIGN_CERT, OF_SIGN_KEY     certificat et clé de signature (PEM)
    OF_CA_CERT                    autorité de certification OpenFlyers (PEM)
Entrées :
    OF_GENERIQUES       plages de numéros de rapports de la bibliothèque, ex. "1-300"
    OF_PERSONNALISES    plages de numéros de rapports du club, ex. "1-60"
"""
import base64
import csv
import datetime as dt
import email.utils
import hashlib
import io
import json
import os
import sys
import tempfile
import time
from urllib.parse import urlencode, urlsplit

import certifi
import requests
from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import padding

PLATEFORME = os.environ.get("OF_PLATEFORME", "aeroclub-saumur").strip("/")
BASE = f"https://openflyers.com/{PLATEFORME}/oauth"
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
}


def fichier_pem(nom):
    contenu = os.environ.get(nom, "").strip()
    if not contenu:
        sys.exit(f"Secret manquant : {nom}")
    f = tempfile.NamedTemporaryFile("w", suffix=".pem", delete=False)
    f.write(contenu + "\n")
    f.close()
    os.chmod(f.name, 0o600)
    return f.name


AUTH = (fichier_pem("OF_AUTH_CERT"), fichier_pem("OF_AUTH_KEY"))
# Le serveur présente un certificat public : on garde les autorités
# habituelles (certifi) et on y ajoute celle d'OpenFlyers, comme le
# recommande la doc (ajout au magasin système, pas remplacement).
CA = tempfile.NamedTemporaryFile("w", suffix=".pem", delete=False).name
with open(CA, "w") as f:
    f.write(open(certifi.where()).read() + "\n" + open(fichier_pem("OF_CA_CERT")).read())
with open(fichier_pem("OF_SIGN_KEY"), "rb") as f:
    CLE_SIGNATURE = serialization.load_pem_private_key(f.read(), password=None)
with open(fichier_pem("OF_SIGN_CERT"), "rb") as f:
    # keyId = empreinte SHA-1 du certificat de signature (doc OpenFlyers)
    KEY_ID = x509.load_pem_x509_certificate(f.read()).fingerprint(hashes.SHA1()).hex()


def corps_formulaire(donnees):
    """Équivalent de http_build_query (tableaux imbriqués compris)."""
    plat = []
    for cle, val in donnees.items():
        if isinstance(val, dict):
            plat += [(f"{cle}[{k}]", v) for k, v in val.items()]
        else:
            plat.append((cle, val))
    return urlencode(plat)


def post(fichier, donnees, jeton=None):
    url = f"{BASE}/{fichier}"
    corps = corps_formulaire(donnees).encode()
    morceaux = urlsplit(url)
    entetes = {
        "Host": morceaux.netloc,
        "Date": email.utils.formatdate(usegmt=True),
        "Content-Type": "application/x-www-form-urlencoded",
        "Digest": "SHA-256=" + base64.b64encode(hashlib.sha256(corps).digest()).decode(),
        "Accept": "application/json",
    }
    signes = [("(request-target)", f"post {morceaux.path}")] + [
        (n.lower(), entetes[n]) for n in ("Host", "Date", "Content-Type", "Digest")
    ]
    chaine = "\n".join(f"{n}: {v}" for n, v in signes).encode()
    signature = base64.b64encode(
        CLE_SIGNATURE.sign(chaine, padding.PKCS1v15(), hashes.SHA256())
    ).decode()
    entetes["Signature"] = (
        f'keyId="{KEY_ID}",algorithm="rsa-sha256",'
        f'headers="{" ".join(n for n, _ in signes)}",signature="{signature}"'
    )
    if jeton:
        entetes["Authorization"] = jeton
    return requests.post(url, data=corps, headers=entetes, cert=AUTH, verify=CA, timeout=60)


def jeton():
    r = post("access_token.php", {
        "grant_type": "client_credentials",
        "client_id": os.environ["OF_CLIENT_ID"],
        "client_secret": os.environ["OF_CLIENT_SECRET"],
        "scope": "genericreports.readonly reports.readonly",
    })
    if r.status_code != 200:
        sys.exit(f"Jeton refusé : HTTP {r.status_code} {r.text[:300]}")
    j = r.json()
    print(f"Jeton obtenu (expire dans {j.get('expires_in')} s)")
    return f"{j.get('token_type', 'Bearer')} {j['access_token']}"


def extraire_csv(texte):
    """La doc dit « CSV dans un conteneur JSON » sans nommer le champ :
    on accepte une chaîne JSON, ou le premier champ texte qui ressemble à un CSV."""
    try:
        val = json.loads(texte)
    except ValueError:
        return texte, "brut"
    if isinstance(val, str):
        return val, "chaine JSON"
    if isinstance(val, dict):
        for cle, v in val.items():
            if isinstance(v, str) and ("\n" in v or ";" in v):
                return v, f"champ « {cle} »"
        return None, "JSON sans CSV (clés : " + ", ".join(map(str, val)) + ")"
    return None, f"JSON {type(val).__name__}"


def decrire(csv_texte):
    """Colonnes et nombre de lignes, sans jamais lire le contenu au-delà."""
    echantillon = csv_texte[:4096]
    try:
        dialecte = csv.Sniffer().sniff(echantillon, delimiters=";,\t|")
    except csv.Error:
        dialecte = csv.excel
        dialecte.delimiter = ";"
    lignes = list(csv.reader(io.StringIO(csv_texte), dialecte))
    if not lignes:
        return [], 0
    return lignes[0], max(len(lignes) - 1, 0)


def plages(texte):
    for morceau in filter(None, (m.strip() for m in texte.split(","))):
        debut, _, fin = morceau.partition("-")
        yield from range(int(debut), int(fin or debut) + 1)


def inventorier(type_ressource, numeros, jeton_):
    trouves, refus = [], {}
    for n in numeros:
        r = post("resources.php", {
            "resource_type": type_ressource,
            "client_id": os.environ["OF_CLIENT_ID"],
            "report_id": n,
            "replacementList": PARAMETRES,
        }, jeton_)
        if r.status_code != 200:
            refus.setdefault(r.status_code, []).append(n)
            continue
        csv_texte, forme = extraire_csv(r.text)
        if csv_texte is None:
            trouves.append((n, forme, [], 0))
        else:
            colonnes, nb = decrire(csv_texte)
            trouves.append((n, forme, colonnes, nb))
        time.sleep(0.2)
    return trouves, refus


def main():
    jeton_ = jeton()
    md = [f"# Inventaire OpenFlyers · {PLATEFORME} · {AUJOURDHUI:%d/%m/%Y}", "",
          "Colonnes et nombre de lignes seulement : aucun contenu n'est affiché.", ""]
    for titre, type_ressource, variable in (
        ("Rapports de la bibliothèque (generic_report)", "generic_report", "OF_GENERIQUES"),
        ("Rapports personnalisés du club (report)", "report", "OF_PERSONNALISES"),
    ):
        numeros = list(plages(os.environ.get(variable, "")))
        if not numeros:
            continue
        trouves, refus = inventorier(type_ressource, numeros, jeton_)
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
