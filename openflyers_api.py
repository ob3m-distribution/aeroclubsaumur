"""
Client de l'API OpenFlyers du club (lecture seule), partagé par
openflyers_ci.py (inventaire) et openflyers_sync.py (tableau de bord).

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
"""
import base64
import csv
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


def _fichier_pem(nom):
    contenu = os.environ.get(nom, "").strip()
    if not contenu:
        sys.exit(f"Secret manquant : {nom}")
    f = tempfile.NamedTemporaryFile("w", suffix=".pem", delete=False)
    f.write(contenu + "\n")
    f.close()
    os.chmod(f.name, 0o600)
    return f.name


def _corps_formulaire(donnees):
    """Équivalent de http_build_query (tableaux imbriqués compris)."""
    plat = []
    for cle, val in donnees.items():
        if isinstance(val, dict):
            plat += [(f"{cle}[{k}]", v) for k, v in val.items()]
        else:
            plat.append((cle, val))
    return urlencode(plat)


class OpenFlyers:
    def __init__(self):
        self.plateforme = os.environ.get("OF_PLATEFORME", "aeroclub-saumur").strip("/")
        self.base = f"https://openflyers.com/{self.plateforme}/oauth"
        self.client_id = os.environ.get("OF_CLIENT_ID", "")
        self.auth = (_fichier_pem("OF_AUTH_CERT"), _fichier_pem("OF_AUTH_KEY"))
        # Le serveur présente un certificat public : on garde les autorités
        # habituelles (certifi) et on y ajoute celle d'OpenFlyers, comme le
        # recommande la doc (ajout au magasin système, pas remplacement).
        self.ca = tempfile.NamedTemporaryFile("w", suffix=".pem", delete=False).name
        with open(self.ca, "w") as f:
            f.write(open(certifi.where()).read() + "\n" + open(_fichier_pem("OF_CA_CERT")).read())
        with open(_fichier_pem("OF_SIGN_KEY"), "rb") as f:
            self.cle = serialization.load_pem_private_key(f.read(), password=None)
        with open(_fichier_pem("OF_SIGN_CERT"), "rb") as f:
            # keyId = empreinte SHA-1 du certificat de signature (doc OpenFlyers)
            self.key_id = x509.load_pem_x509_certificate(f.read()).fingerprint(hashes.SHA1()).hex()
        self.jeton = None

    def _post(self, fichier, donnees, avec_jeton=True):
        url = f"{self.base}/{fichier}"
        corps = _corps_formulaire(donnees).encode()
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
        signature = base64.b64encode(self.cle.sign(chaine, padding.PKCS1v15(), hashes.SHA256())).decode()
        entetes["Signature"] = (
            f'keyId="{self.key_id}",algorithm="rsa-sha256",'
            f'headers="{" ".join(n for n, _ in signes)}",signature="{signature}"'
        )
        if avec_jeton:
            entetes["Authorization"] = self.jeton or self.obtenir_jeton()
        return requests.post(url, data=corps, headers=entetes, cert=self.auth, verify=self.ca, timeout=90)

    def obtenir_jeton(self):
        r = self._post("access_token.php", {
            "grant_type": "client_credentials",
            "client_id": self.client_id,
            "client_secret": os.environ.get("OF_CLIENT_SECRET", ""),
            "scope": "genericreports.readonly reports.readonly",
        }, avec_jeton=False)
        if r.status_code != 200:
            sys.exit(f"Jeton refusé : HTTP {r.status_code} {r.text[:300]}")
        j = r.json()
        self.jeton = f"{j.get('token_type', 'Bearer')} {j['access_token']}"
        return self.jeton

    def brut(self, numero, parametres=None, personnalise=False):
        """Réponse HTTP brute d'un rapport (pour l'inventaire)."""
        return self._post("resources.php", {
            "resource_type": "report" if personnalise else "generic_report",
            "client_id": self.client_id,
            "report_id": numero,
            "replacementList": parametres or {},
        })

    def rapport(self, numero, parametres=None, personnalise=False, essais=3):
        """Lignes du rapport sous forme de dictionnaires (colonne -> texte)."""
        for essai in range(essais):
            r = self.brut(numero, parametres, personnalise)
            if r.status_code == 200:
                texte, _ = extraire_csv(r.text)
                return lire_csv(texte or "")
            if r.status_code < 500 or essai == essais - 1:
                raise RuntimeError(f"Rapport {numero} : HTTP {r.status_code}")
            time.sleep(3 * (essai + 1))
        return []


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


def _dialecte(csv_texte):
    try:
        return csv.Sniffer().sniff(csv_texte[:4096], delimiters=";,\t|")
    except csv.Error:
        class PointVirgule(csv.excel):
            delimiter = ";"
        return PointVirgule


def colonnes_et_nombre(csv_texte):
    lignes = list(csv.reader(io.StringIO(csv_texte), _dialecte(csv_texte)))
    if not lignes:
        return [], 0
    return lignes[0], max(len(lignes) - 1, 0)


def lire_csv(csv_texte):
    if not csv_texte.strip():
        return []
    return list(csv.DictReader(io.StringIO(csv_texte), dialect=_dialecte(csv_texte)))
