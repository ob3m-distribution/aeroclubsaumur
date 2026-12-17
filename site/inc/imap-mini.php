<?php
declare(strict_types=1);

/* ==================================================================
   Client IMAP minimal (sans l'extension php-imap, absente de nombreux
   hébergements mutualisés). Juste ce qu'il faut pour lire les
   nouveaux messages d'une boîte : connexion TLS, LOGIN, SELECT,
   recherche des non lus, lecture d'un message, marquage « lu ».
   ================================================================== */

final class ImapMini
{
    /** @var resource|null */
    private $flux = null;
    private int $n = 0;

    public function __construct(private string $hote, private int $port = 993, private bool $tls = true, private int $delai = 20) {}

    public function connecter(): void
    {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $f = @stream_socket_client(($this->tls ? 'ssl://' : 'tcp://') . $this->hote . ':' . $this->port,
            $errno, $errstr, $this->delai, STREAM_CLIENT_CONNECT, $ctx);
        if (!$f) throw new RuntimeException("Connexion IMAP impossible ($errstr)");
        stream_set_timeout($f, $this->delai);
        $this->flux = $f;
        $accueil = (string) fgets($f);
        if (!str_starts_with($accueil, '* OK') && !str_starts_with($accueil, '* PREAUTH')) {
            throw new RuntimeException('Accueil IMAP inattendu');
        }
    }

    private static function citer(string $s): string
    {
        return '"' . addcslashes($s, "\\\"") . '"';
    }

    /**
     * Envoie une commande et lit la réponse complète.
     * @return array{ok:bool, lignes:string[], litteraux:string[], fin:string}
     */
    private function commande(string $cmd): array
    {
        $tag = 'A' . (++$this->n);
        fwrite($this->flux, $tag . ' ' . $cmd . "\r\n");
        $lignes = [];
        $litteraux = [];
        while (true) {
            $l = fgets($this->flux);
            if ($l === false) throw new RuntimeException('Connexion IMAP interrompue');
            // Littéral : « ... {123}\r\n » suivi de 123 octets, puis la suite de la ligne.
            while (preg_match('/\{(\d+)\}\r?\n$/', $l, $m)) {
                $taille = (int) $m[1];
                $data = '';
                while (strlen($data) < $taille) {
                    $part = fread($this->flux, $taille - strlen($data));
                    if ($part === false || $part === '') throw new RuntimeException('Lecture IMAP interrompue');
                    $data .= $part;
                }
                $litteraux[] = $data;
                $l .= '[[litteral]]' . (string) fgets($this->flux);
            }
            if (str_starts_with($l, $tag . ' ')) {
                return ['ok' => str_starts_with($l, $tag . ' OK'), 'lignes' => $lignes, 'litteraux' => $litteraux, 'fin' => trim($l)];
            }
            $lignes[] = $l;
        }
    }

    public function identifier(string $utilisateur, string $mdp): void
    {
        $r = $this->commande('LOGIN ' . self::citer($utilisateur) . ' ' . self::citer($mdp));
        if (!$r['ok']) throw new RuntimeException('Identifiants IMAP refusés');
    }

    public function ouvrir(string $boite = 'INBOX'): void
    {
        $r = $this->commande('SELECT ' . self::citer($boite));
        if (!$r['ok']) throw new RuntimeException('Boîte IMAP introuvable');
    }

    /** @return int[] identifiants (UID) des messages non lus */
    public function non_lus(): array
    {
        $r = $this->commande('UID SEARCH UNSEEN');
        foreach ($r['lignes'] as $l) {
            if (preg_match('/^\* SEARCH ?(.*)$/', trim($l), $m)) {
                return array_map('intval', array_filter(preg_split('/\s+/', trim($m[1]))));
            }
        }
        return [];
    }

    /** Contenu brut d'un message (sans le marquer comme lu). */
    public function lire(int $uid): string
    {
        $r = $this->commande('UID FETCH ' . $uid . ' (BODY.PEEK[])');
        if (!$r['ok'] || !$r['litteraux']) throw new RuntimeException('Message IMAP illisible');
        return $r['litteraux'][0];
    }

    public function marquer_lu(int $uid): void
    {
        $this->commande('UID STORE ' . $uid . ' +FLAGS (\\Seen)');
    }

    public function fermer(): void
    {
        if ($this->flux) {
            try { $this->commande('LOGOUT'); } catch (Throwable $e) { /* sans importance */ }
            @fclose($this->flux);
            $this->flux = null;
        }
    }
}
