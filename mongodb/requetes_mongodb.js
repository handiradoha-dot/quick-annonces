// Sprint 5 – QuickAnnonces : requêtes et agrégations MongoDB
// À exécuter dans mongosh (onglet "MONGOSH" de MongoDB Compass) :
//   use quickannonces
// Les filtres de l'étape 5 peuvent aussi être collés dans la barre "Filter" de Compass.

use("quickannonces");

// ---------------------------------------------------------------
// Étape 3 – Collection et index (annonce_id unique = pas de doublon)
// ---------------------------------------------------------------
db.createCollection("annonces_validees");
db.annonces_validees.createIndex({ annonce_id: 1 }, { unique: true, name: "uniq_annonce_id" });
db.annonces_validees.createIndex({ ville: 1 }, { name: "idx_ville" });
db.annonces_validees.createIndex({ categorie: 1 }, { name: "idx_categorie" });

// Exemple de document (inséré automatiquement par PHP lors de la validation) :
// {
//   annonce_id: 125, titre: "PC Portable HP", categorie: "Informatique",
//   ville: "Tanger", prix: 4500, vendeur: "Ali",
//   date_validation: ISODate(), statut: "validee"
// }

// ---------------------------------------------------------------
// Étape 5 – Filtres (Compass > Filter)
// ---------------------------------------------------------------
// Annonces de Tanger
db.annonces_validees.find({ ville: "Tanger" });

// Annonces dont le prix dépasse 3000 DH
db.annonces_validees.find({ prix: { $gt: 3000 } });

// Annonces de la catégorie Informatique
db.annonces_validees.find({ categorie: "Informatique" });
// Nom exact de la catégorie dans l'application
db.annonces_validees.find({ categorie: "Informatique / PC" });

// ---------------------------------------------------------------
// Étape 6 – Agrégations
// ---------------------------------------------------------------
// 1. Nombre d'annonces par ville
db.annonces_validees.aggregate([
  { $group: { _id: "$ville", total: { $sum: 1 } } },
  { $sort: { total: -1 } }
]);

// 2. Prix moyen des annonces par ville
db.annonces_validees.aggregate([
  { $group: { _id: "$ville", prix_moyen: { $avg: "$prix" } } }
]);

// 3. Nombre d'annonces par catégorie
db.annonces_validees.aggregate([
  { $group: { _id: "$categorie", total: { $sum: 1 } } }
]);

// Bonus : rapport complet par ville (nombre + prix moyen arrondi)
db.annonces_validees.aggregate([
  { $group: { _id: "$ville", nombre_annonces: { $sum: 1 }, prix_moyen: { $avg: "$prix" } } },
  { $project: { _id: 0, ville: "$_id", nombre_annonces: 1, prix_moyen: { $round: ["$prix_moyen", 0] } } },
  { $sort: { nombre_annonces: -1 } }
]);
