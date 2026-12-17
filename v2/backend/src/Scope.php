<?php
declare(strict_types=1);

namespace App;

/**
 * Portée de l'utilisateur connecté, d'après la session :
 * global = tout, domain = ses domaines (domain_admins), user = sa propre adresse.
 */
final class Scope
{
    /** Fragment SQL + paramètres limitant la colonne d'adresse $col à la portée de la session. */
    public static function sql(string $col): array
    {
        $role = $_SESSION['role'] ?? 'user';
        if ($role === 'global') {
            return ['1=1', []];
        }
        if ($role === 'domain') {
            // Un nom de domaine ne contient ni % ni _ : on ignore tout ce qui n'en est pas un.
            $doms = array_values(array_filter((array) ($_SESSION['domains'] ?? []), fn ($d) => preg_match('/^[a-z0-9.-]+$/i', (string) $d)));
            if (!$doms) {
                return ['0=1', []];
            }
            $or = implode(' OR ', array_fill(0, count($doms), "$col LIKE ?"));
            return ["($or)", array_map(fn ($d) => '%@' . strtolower($d), $doms)];
        }
        return ["$col = ?", [strtolower((string) ($_SESSION['username'] ?? ''))]];
    }

    public static function allows(string $email): bool
    {
        $email = strtolower($email);
        $role = $_SESSION['role'] ?? 'user';
        if ($role === 'global') {
            return true;
        }
        if ($role === 'domain') {
            $dom = substr(strrchr($email, '@') ?: '', 1);
            return $dom !== '' && in_array($dom, array_map('strtolower', (array) ($_SESSION['domains'] ?? [])), true);
        }
        return $email === strtolower((string) ($_SESSION['username'] ?? ''));
    }

    /** Garde d'authentification partagée par les modules. */
    public static function authenticated(): bool
    {
        return !empty($_SESSION['username']);
    }
}
