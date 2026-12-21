<?php

declare(strict_types=1);

namespace Subalcatel\Club\Identity\Exports;

use Subalcatel\Club\Identity\DiveLevels;
use Subalcatel\Club\Identity\ProfileFields;
use Subalcatel\Club\Policy\EligibilityPolicy;
use Subalcatel\Club\Identity\Members;
use Subalcatel\Club\Exports\Export;
use Subalcatel\Club\Membership\ApplicationService;
use Subalcatel\Club\Membership\Exports\MembershipDetailExport;

/**
 * Exports centrés sur les membres.
 */
final class MembersExport extends Export
{
    /** Niveau affiché quand la fiche n'en porte aucun : un débutant, faute de mieux. */
    public const DEFAULT_LEVEL = 'N0';

    /** Libellés des dossiers retenus dans une saison. */
    private const APPLICATION_STATES = [
        ApplicationService::STATUS_AWAITING_PAYMENT  => 'En attente de paiement',
        ApplicationService::STATUS_PAYMENT_CONFIRMED => 'À valider (secrétariat)',
        ApplicationService::STATUS_ACTIVE            => 'Active',
    ];

    public function key(): string
    {
        return 'members';
    }

    public function label(): string
    {
        return 'Liste des adhérents';
    }

    public function description(): string
    {
        return 'Identité, contact, niveau et état de l’adhésion. L’export courant du secrétariat. '
            . 'Tous les membres, ou seulement ceux qui ont un dossier dans la saison choisie, '
            . 'avec l’état de ce dossier.';
    }

    public function capability(): string
    {
        return 'sub_export_members';
    }

    public function columns(): array
    {
        return [
            'Nom', 'Prénom', 'Courriel', 'Téléphone mobile', 'Niveau',
            'N° licence FFESSM', 'Adhésion', 'Valable jusqu’au', 'Contact d’urgence',
            'Véhicule principal', 'Second véhicule',
        ];
    }

    /**
     * Sans saison : tous les comptes du club, adhésion lue sur le compte.
     * Avec une saison : les seuls membres qui y ont un dossier soumis, et l'état
     * de ce dossier — un dossier en attente de paiement n'a encore rien posé
     * sur le compte, l'export du jour le dirait « sans adhésion ».
     */
    public function rows(array $args = []): array
    {
        $campaignId   = (int) ($args['campaign_id'] ?? 0);
        $applications = $campaignId > 0 ? self::applicationsByUser($campaignId) : null;

        $policy = new EligibilityPolicy();
        $rows   = [];

        foreach (Members::all() as $user) {
            if ($applications !== null) {
                $application = $applications[$user->ID] ?? null;

                if ($application === null) {
                    continue;
                }

                $state = self::APPLICATION_STATES[$application['status']] ?? $application['status'];
                $until = (string) $application['valid_until'];
            } else {
                $membership = $policy->hasActiveMembership($user->ID);
                $state      = $membership->allowed ? 'Active' : $membership->shortLabel();
                $until      = (string) get_user_meta($user->ID, 'sub_membership_valid_until', true);
            }

            $rows[] = [
                $user->last_name ?: $user->display_name,
                $user->first_name,
                $user->user_email,
                ProfileFields::get($user->ID, 'mobile') ?: ProfileFields::get($user->ID, 'phone'),
                DiveLevels::forUser($user->ID)?->name ?? self::DEFAULT_LEVEL,
                ProfileFields::get($user->ID, 'licence_number'),
                $state,
                Members::frDate($until),
                trim(ProfileFields::get($user->ID, 'emergency_contact') . ' ' . ProfileFields::get($user->ID, 'emergency_phone')),
                ProfileFields::get($user->ID, 'vehicle_1'),
                ProfileFields::get($user->ID, 'vehicle_2'),
            ];
        }

        return $rows;
    }

    /**
     * Le dossier de chaque membre dans une saison, mêmes statuts que le détail
     * des adhésions. Deux dossiers pour un membre : le plus récent l'emporte.
     *
     * @return array<int, array{status: string, valid_until: string}>
     */
    private static function applicationsByUser(int $campaignId): array
    {
        global $wpdb;

        $statuses     = MembershipDetailExport::REPORTED_STATUSES;
        $placeholders = implode(',', array_fill(0, count($statuses), '%s'));

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT user_id, status, valid_until
                 FROM {$wpdb->prefix}sub_applications
                 WHERE campaign_id = %d AND status IN ({$placeholders})
                 ORDER BY id ASC",
                array_merge([$campaignId], $statuses)
            ),
            ARRAY_A
        ) ?: [];

        $byUser = [];
        foreach ($rows as $row) {
            $byUser[(int) $row['user_id']] = ['status' => (string) $row['status'], 'valid_until' => (string) $row['valid_until']];
        }

        return $byUser;
    }
}
