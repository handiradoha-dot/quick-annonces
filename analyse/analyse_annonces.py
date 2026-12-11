"""Sprint 5 – QuickAnnonces : analyse des annonces validées (MongoDB Atlas).

Étapes :
  1. Connexion à MongoDB Atlas (PyMongo) avec la variable MONGODB_URI.
  2. Récupération des documents de quickannonces.annonces_validees.
  3. Chargement dans un DataFrame Pandas.
  4. Nombre d'annonces et prix moyen par ville.
  5. Graphique (Matplotlib) : nombre d'annonces par ville.
  6. Export CSV : rapport_annonces_ville.csv

Utilisation (depuis le dossier du projet) :
  pip install -r analyse/requirements.txt
  python analyse/analyse_annonces.py
MONGODB_URI est lu depuis l'environnement, sinon depuis le fichier .env du projet.
"""

from __future__ import annotations

import os
import sys
from pathlib import Path

import matplotlib

matplotlib.use("Agg")  # génère l'image sans fenêtre (fonctionne aussi en terminal)
import matplotlib.pyplot as plt
import pandas as pd
from pymongo import MongoClient

ROOT = Path(__file__).resolve().parent.parent
OUTPUT_DIR = Path(__file__).resolve().parent
CSV_FILE = OUTPUT_DIR / "rapport_annonces_ville.csv"
CHART_FILE = OUTPUT_DIR / "graphique_annonces_ville.png"
DB_NAME_DEFAULT = "quickannonces"
COLLECTION = "annonces_validees"


def load_env_file(path: Path) -> None:
    """Charge les variables KEY=VALUE du fichier .env sans écraser l'environnement."""
    if not path.is_file():
        return
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, value = line.split("=", 1)
        value = value.strip().strip('"').strip("'")
        if value:
            os.environ.setdefault(key.strip(), value)


def fetch_annonces(uri: str, db_name: str) -> list[dict]:
    """Connexion à Atlas et récupération des annonces validées."""
    client = MongoClient(uri, serverSelectionTimeoutMS=8000, appname="QuickAnnonces-Analyse")
    try:
        client.admin.command("ping")
        projection = {"_id": 0, "annonce_id": 1, "titre": 1, "categorie": 1,
                      "ville": 1, "prix": 1, "vendeur": 1, "date_validation": 1, "statut": 1}
        return list(client[db_name][COLLECTION].find({}, projection))
    finally:
        client.close()


def build_dataframe(documents: list[dict]) -> pd.DataFrame:
    df = pd.DataFrame(documents)
    for column in ("annonce_id", "titre", "categorie", "ville", "prix", "vendeur"):
        if column not in df.columns:
            df[column] = None
    df["ville"] = df["ville"].fillna("Inconnue").astype(str).str.strip().str.title()
    df["prix"] = pd.to_numeric(df["prix"], errors="coerce")
    return df


def rapport_par_ville(df: pd.DataFrame) -> pd.DataFrame:
    """Nombre d'annonces et prix moyen par ville, trié par nombre décroissant."""
    rapport = (
        df.groupby("ville")
        .agg(nombre_annonces=("annonce_id", "count"), prix_moyen=("prix", "mean"))
        .reset_index()
        .rename(columns={"ville": "Ville", "nombre_annonces": "Nombre d'annonces",
                         "prix_moyen": "Prix moyen (DH)"})
        .sort_values(["Nombre d'annonces", "Ville"], ascending=[False, True])
        .reset_index(drop=True)
    )
    rapport["Prix moyen (DH)"] = rapport["Prix moyen (DH)"].round(2)
    return rapport


def generer_graphique(rapport: pd.DataFrame, path: Path) -> None:
    fig, ax = plt.subplots(figsize=(10, 6))
    bars = ax.bar(rapport["Ville"], rapport["Nombre d'annonces"], color="#2a6fdb")
    ax.bar_label(bars, padding=3)
    ax.set_title("QuickAnnonces – Nombre d'annonces validées par ville")
    ax.set_xlabel("Ville")
    ax.set_ylabel("Nombre d'annonces")
    ax.spines[["top", "right"]].set_visible(False)
    plt.xticks(rotation=30, ha="right")
    fig.tight_layout()
    fig.savefig(path, dpi=150)
    plt.close(fig)


def main() -> int:
    load_env_file(ROOT / ".env")
    uri = os.environ.get("MONGODB_URI")
    if not uri:
        print("Erreur : définissez MONGODB_URI (variable d'environnement ou fichier .env).", file=sys.stderr)
        return 1
    db_name = os.environ.get("MONGODB_DB", DB_NAME_DEFAULT)

    documents = fetch_annonces(uri, db_name)
    print(f"{len(documents)} annonce(s) récupérée(s) depuis {db_name}.{COLLECTION}")
    if not documents:
        print("Aucune annonce validée : validez une annonce dans l'admin puis relancez.")
        return 0

    df = build_dataframe(documents)
    rapport = rapport_par_ville(df)

    print("\nRapport par ville :")
    print(rapport.to_string(index=False))

    rapport.to_csv(CSV_FILE, index=False, encoding="utf-8-sig")  # utf-8-sig : accents OK dans Excel
    generer_graphique(rapport, CHART_FILE)

    print("\nNombre d'annonces par catégorie :")
    print(df["categorie"].value_counts().to_string())
    print(f"\nCSV exporté : {CSV_FILE}")
    print(f"Graphique   : {CHART_FILE}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
