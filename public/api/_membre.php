<?php
/**
 * YAAC — Paiements Wave et Orange Money, validés d'un clic.
 *
 * Le lien Wave est statique, au montant exact de l'adhésion : le visiteur ne
 * peut pas payer un autre montant. Mais ni ce lien ni un transfert Orange
 * Money ne disent au site QUI a payé — il n'y a pas de webhook comme chez
 * Chariow. Envoyer la carte sur un simple « J'ai payé » la donnerait à
 * quiconque clique. D'où le parcours :
 *
 *   1. le visiteur remplit le formulaire → `candidature` (adhesion-init.php)
 *   2. il paie, clique « J'ai payé » en confirmant le numéro qui a payé
 *      → e-mail à l'équipe avec un lien signé (paiement-declare.php)
 *   3. le trésorier voit ce numéro dans Wave Business / OM, clique « Valider »
 *      → numéro YAAC + e-mail de carte (valider.php)
 *
 * `membre.chariow_sale_id` reçoit `wave:<jeton>` ou `om:<jeton>` : l'index
 * unique empêche de valider deux fois la même candidature, sans migration.
 */

declare(strict_types=1);

/** Moyens de paiement validés à la main, et leur libellé. */
const YAAC_PAIEMENTS_MANUELS = ['wave' => 'Wave', 'om' => 'Orange Money'];

/**
 * Paiements confirmés automatiquement (webhook) mais soumis, depuis le
 * 03/12/2026, à l'approbation du bureau : la carte ne part qu'après la
 * vérification de l'identité. Le paiement, lui, est acquis et non remboursable.
 */
const YAAC_PAIEMENTS_AUTOMATIQUES = ['chariow' => 'Carte bancaire (Chariow)', 'wave_api' => 'Wave (paiement en ligne)'];

/** Tous les modes qu'accepte la page de validation du bureau. */
function yaac_mode_validation_connu(string $mode): bool
{
    return isset(YAAC_PAIEMENTS_MANUELS[$mode]) || isset(YAAC_PAIEMENTS_AUTOMATIQUES[$mode]);
}

function yaac_libelle_paiement(string $mode): string
{
    return YAAC_PAIEMENTS_MANUELS[$mode] ?? YAAC_PAIEMENTS_AUTOMATIQUES[$mode] ?? $mode;
}

/**
 * Enregistre un paiement confirmé par webhook sur la candidature, SANS créer
 * le membre, puis demande au bureau de vérifier l'identité et d'approuver.
 *
 * @return bool false si le paiement était déjà enregistré (réémission du webhook)
 */
function yaac_enregistrer_paiement(PDO $pdo, array $c, string $mode, ?string $ref, ?string $licence,
                                   ?int $montant_centimes, ?string $devise, array $config): bool
{
    $maj = $pdo->prepare(
        'UPDATE candidature SET paye_le = NOW(), paiement_mode = ?, paiement_ref = ?, paiement_licence = ?,
                paiement_montant = ?, paiement_devise = ?
          WHERE id = ? AND paye_le IS NULL'
    );
    $maj->execute([$mode, $ref !== null ? mb_substr($ref, 0, 64) : null, $licence, $montant_centimes, $devise, (int) $c['id']]);
    if ($maj->rowCount() === 0) {
        return false;
    }

    yaac_log('paiement_en_attente_approbation', ['email' => $c['email'], 'mode' => $mode, 'ref' => $ref]);

    $lien = yaac_lien_validation((string) $c['jeton'], $mode, $config);
    $nom = trim($c['prenom'] . ' ' . $c['nom']);
    $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $sans_piece = empty($c['piece_fichier']) || empty($c['photo_fichier']);
    $alerte = $sans_piece
        ? "Attention : aucune pièce d'identité ni photo dans le dossier. Demandez-les au candidat avant d'approuver."
        : 'La photo, la pièce et la motivation sont sur la page d\'approbation.';
    $html = '<p>Paiement <strong>' . $h(yaac_libelle_paiement($mode)) . '</strong> reçu de <strong>' . $h($nom)
        . '</strong> (' . $h((string) $c['email']) . ').</p><p>Le paiement est acquis. La carte de membre ne partira '
        . 'qu\'après votre approbation.</p><p>' . $h($alerte) . '</p>'
        . '<p><a href="' . $h($lien) . '" style="background:#006738;color:#fff;padding:12px 18px;border-radius:6px;'
        . 'text-decoration:none;font-weight:700">Vérifier l\'identité et approuver</a></p>'
        . '<p>Ou depuis le tableau de bord : <a href="' . $h($config['liens']['site'] . '/api/bureau.php?vue=approuver')
        . '">Adhésions à approuver</a>.</p>';
    $texte = 'Paiement ' . yaac_libelle_paiement($mode) . " reçu de $nom ({$c['email']}).\n"
        . "Le paiement est acquis. La carte ne partira qu'après votre approbation.\n$alerte\n\n"
        . "Vérifier l'identité et approuver : $lien\n";
    try {
        yaac_envoyer((string) ($config['paiement']['notifier'] ?? $config['mail']['reply_to']),
            "À approuver : adhésion de $nom", $html, $texte, $config);
    } catch (Throwable $e) {
        // Le paiement est enregistré ; la demande reste visible en base (paye_le
        // renseigné, membre_id vide) et le lien peut être renvoyé à la main.
        yaac_log('approbation_mail_echec', ['email' => $c['email'], 'message' => $e->getMessage()]);
    }
    return true;
}

/** Numéro de téléphone réduit à ses chiffres, ou '' s'il n'est pas plausible. */
function yaac_numero_propre(string $brut): string
{
    $n = preg_replace('/\D+/', '', $brut) ?? '';
    return (strlen($n) >= 6 && strlen($n) <= 15) ? $n : '';
}

/**
 * Signature du lien de validation envoyé à l'équipe.
 *
 * Le jeton de candidature seul ne suffit pas : il est renvoyé au navigateur
 * du visiteur, qui pourrait sinon valider sa propre adhésion sans payer.
 */
function yaac_signature_validation(string $jeton, string $mode): string
{
    $secret = (string) (yaac_config()['verification_secret'] ?? '');
    if ($secret === '') {
        throw new RuntimeException('verification_secret absent de config.php');
    }
    return hash_hmac('sha256', 'valider|' . $jeton . '|' . $mode, $secret);
}

function yaac_signature_validation_ok(string $jeton, string $mode, string $fournie): bool
{
    if ($fournie === '') {
        return false;
    }
    return hash_equals(yaac_signature_validation($jeton, $mode), $fournie);
}

/** Lien de validation, à cliquer par le trésorier. */
function yaac_lien_validation(string $jeton, string $mode, array $config): string
{
    return $config['liens']['site'] . '/api/valider.php?' . http_build_query([
        'j' => $jeton,
        'm' => $mode,
        's' => yaac_signature_validation($jeton, $mode),
    ]);
}

/** Envoie un e-mail par le transport configuré. Lève une exception en cas d'échec. */
function yaac_envoyer(string $a, string $sujet, string $html, string $texte, array $config): void
{
    if (($config['mail']['transport'] ?? 'mail') === 'smtp') {
        yaac_smtp_envoyer($a, $sujet, $html, $texte, $config);
    } else {
        yaac_mail_envoyer($a, $sujet, $html, $texte, $config);
    }
}

/** Montant de l'adhésion en FCFA, pour l'e-mail et l'enregistrement. */
function yaac_montant_adhesion(array $config): int
{
    return (int) ($config['paiement']['montant'] ?? 6000);
}

/**
 * Crée le membre à partir d'une candidature payée par Wave ou OM.
 *
 * Même écriture que le webhook Chariow (adhesion.php), en transaction, puis
 * envoi de la carte APRÈS le commit : si le SMTP tombe, le membre existe et
 * l'envoi reste rejouable.
 *
 * Lève PDOException code 23000 si l'e-mail ou la candidature sont déjà pris.
 *
 * @return array{numero: string, carte_envoyee: bool, erreur: ?string}
 */
function yaac_creer_membre_manuel(PDO $pdo, array $c, string $mode, array $config, ?string $transaction = null): array
{
    $aujourdhui = new DateTimeImmutable('today');
    $expiration = $aujourdhui->modify('+' . (int) $config['adhesion']['validite_annees'] . ' years');

    $membre = [
        'prenom'          => (string) $c['prenom'],
        'nom'             => (string) $c['nom'],
        'email'           => (string) $c['email'],
        'role'            => (string) $config['adhesion']['role_defaut'],
        'date_adhesion'   => $aujourdhui->format('Y-m-d'),
        'date_expiration' => $expiration->format('Y-m-d'),
    ];

    $pdo->beginTransaction();
    try {
        $membre['numero'] = yaac_prochain_numero($pdo);

        $pdo->prepare(
            'INSERT INTO membre
               (numero, prenom, nom, email, telephone, date_naissance,
                pays_origine, pays_residence, motivation, benevolat, source,
                statuts_acceptes, role, date_adhesion, date_expiration, statut,
                chariow_sale_id, chariow_license, montant_centimes, devise, photo_fichier)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $membre['numero'], $membre['prenom'], $membre['nom'], $membre['email'],
            $c['telephone'] ?? null, $c['date_naissance'] ?? null,
            $c['pays_origine'] ?? null, $c['pays_residence'] ?? null,
            $c['motivation'] ?? null, $c['benevolat'] ?? null, $c['source'] ?? null,
            (int) ($c['statuts_acceptes'] ?? 0),
            $membre['role'], $membre['date_adhesion'], $membre['date_expiration'], 'actif',
            // Vente Chariow : son identifiant tel quel (les événements de licence
            // et l'idempotence s'appuient dessus). Autres : mode:transaction ou mode:jeton.
            $mode === 'chariow' && !empty($c['paiement_ref'])
                ? (string) $c['paiement_ref']
                : mb_substr(($mode === 'wave_api' ? 'wave' : $mode) . ':' . ($transaction ?? $c['paiement_ref'] ?? $c['jeton']), 0, 64),
            $c['paiement_licence'] ?? null,
            isset($c['paiement_montant']) ? (int) $c['paiement_montant'] : yaac_montant_adhesion($config) * 100,
            $c['paiement_devise'] ?? 'XOF',
            $c['photo_fichier'] ?? null,
        ]);

        // Paiement manuel (OM, Wave sans API) : la validation du trésorier vaut
        // constat du paiement ; on le date ici pour que la demande soit complète.
        $pdo->prepare('UPDATE candidature SET membre_id = ?, paye_le = COALESCE(paye_le, NOW()),
                              paiement_mode = COALESCE(paiement_mode, ?) WHERE id = ?')
            ->execute([(int) $pdo->lastInsertId(), $mode, (int) $c['id']]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    // Depuis le 05/12/2026 : la carte est fabriquée par le serveur (photo de la
    // demande), archivée et jointe à l'e-mail. Voir _carte.php.
    if (function_exists('yaac_delivrer_carte')) {
        $membre['photo_fichier'] = $c['photo_fichier'] ?? null;
        $envoi = yaac_delivrer_carte($pdo, $membre, $config);
    } else {
        $envoi = yaac_envoyer_carte($membre);
        $pdo->prepare(
            'UPDATE membre SET carte_envoyee_le = ?, carte_erreur = ? WHERE numero = ?'
        )->execute([
            $envoi['ok'] ? gmdate('Y-m-d H:i:s') : null,
            $envoi['ok'] ? null : $envoi['erreur'],
            $membre['numero'],
        ]);
    }

    yaac_log('adhesion_manuelle_creee', [
        'numero'        => $membre['numero'],
        'email'         => $membre['email'],
        'paiement'      => $mode,
        'carte_envoyee' => $envoi['ok'],
    ]);

    return ['numero' => $membre['numero'], 'carte_envoyee' => $envoi['ok'], 'erreur' => $envoi['erreur']];
}
