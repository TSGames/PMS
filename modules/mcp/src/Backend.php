<?php

namespace Pms\Modules\Mcp;

use Pms\Backend\Controller\Controller;
use Pms\Backend\View\Components;
use Pms\Backend\View\Form;
use Pms\Module\Registry;
use Pms\Support\Auth;
use Pms\Support\Flash;
use Pms\Support\Html;
use Pms\Support\Request;

/**
 * Backend area of the MCP module: tokens, setup hint, log.
 *
 * Administrators only, whatever module rights a moderator has: a token
 * acts on the whole site. The level "with code" can only be given by a
 * super administrator, as [php] blocks run code on the server.
 */
final class Backend extends Controller
{
    #[\Override]
    public function action(): string
    {
        return 'mod_mcp';
    }

    #[\Override]
    public function permissionError(): ?string
    {
        return Auth::isLoggedIn() ? null
            : '<div class="notice notice-error">Ihre Berechtigungen sind zu niedrig, um diesen Bereich anzuzeigen!</div>';
    }

    #[\Override]
    public function handle(): string
    {
        if (Request::submitted('token_create')) {
            $this->create();
        }
        if (Request::submitted('token_revoke')) {
            $this->revoke();
        }
        return $this->page();
    }

    private function create(): never
    {
        if ($this->checkToken()) {
            $name = mb_substr(Request::string('name'), 0, 60);
            $level = Request::int('level', Tokens::READ);
            if ($name === '' || !isset(Tokens::LEVELS[$level])) {
                Flash::error('Bitte einen Namen angeben, zum Beispiel „Laptop“.');
            } elseif ($level === Tokens::CODE && !Auth::isSuperAdmin()) {
                Flash::error('„Schreiben mit Code“ darf nur ein Super-Administrator vergeben.');
            } else {
                $plain = Tokens::create($name, $level, Auth::userId(), Request::checkbox('design') === 1);
                Flash::success('Token „' . Html::e($name) . '“ erstellt. Es wird nur jetzt angezeigt, danach lässt es sich nicht mehr ablesen:<br>'
                    . '<code>' . Html::e($plain) . '</code>');
            }
        }
        $this->redirect();
    }

    private function revoke(): never
    {
        if ($this->checkToken()) {
            Tokens::revoke(Request::int('token_id'));
            Flash::success('Token gesperrt. Es funktioniert sofort nicht mehr.');
        }
        $this->redirect();
    }

    private function page(): string
    {
        $url = Registry::endpointUrl('mcp', 'rpc');
        $address = $this->origin() . $url;

        $html = Components::pageHeader(
            'KI-Zugang (MCP)',
            'Lässt Claude Code Inhalte dieser Website lesen und bearbeiten. Ohne Token bleibt die Schnittstelle zu.'
        );

        $host = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
        if (!$this->secure() && !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            $html .= '<div class="notice notice-warn">Diese Seite wurde ohne HTTPS geöffnet. Die Schnittstelle selbst nimmt außerhalb von localhost nur HTTPS an; '
                . 'hinter einem Proxy muss dieser „X-Forwarded-Proto: https“ weitergeben.</div>';
        }

        $html .= '<div class="form-card"><div class="form-section"><h3 class="form-section-title">Einrichten</h3>'
            . '<p>1. Unten ein Token erstellen und kopieren.<br>2. In einem Terminal ausführen:</p>'
            . '<pre><code>claude mcp add --transport http pms "' . Html::e($address)
            . '" --header "Authorization: Bearer &lt;TOKEN&gt;"</code></pre>'
            . '<p class="field-hint">Danach kann Claude Code Inhalte lesen und (je nach Berechtigung) ändern. '
            . 'Jede Änderung wird unten protokolliert; die frühere Fassung bleibt gesichert und lässt sich wiederherstellen. '
            . 'Gelöscht wird über die Schnittstelle nichts.</p></div></div>';

        $rows = [];
        foreach (Tokens::all() as $token) {
            $revoked = (int)$token->revoked === 1;
            $rows[] = [
                Html::e((string)$token->name),
                '<code>' . Html::e((string)$token->hint) . '</code>',
                Html::e((Tokens::LEVELS[(int)$token->level] ?? '?') . ((int)($token->design ?? 0) === 1 ? ' + Design' : '')),
                Html::e((string)$token->user_name),
                Html::e(date('d.m.Y', (int)$token->created)),
                (int)$token->last_used > 0 ? Html::e(date('d.m.Y H:i', (int)$token->last_used)) : 'nie',
                $revoked ? Components::chip('Gesperrt', 'danger')
                    : Html::formOpen($this->action())
                    . Html::hidden('token_id', (int)$token->id)
                    . '<button type="submit" name="token_revoke" value="1" class="btn btn-secondary btn-sm" '
                    . 'onclick="return confirm(\'Token sperren? Verbundene Geräte verlieren den Zugriff.\')">Sperren</button>'
                    . Html::formClose(),
            ];
        }
        $html .= '<h3 class="form-section-title">Tokens</h3>' . Components::table(
            [
                ['label' => 'Name', 'class' => 'cell-title'],
                ['label' => 'Token'],
                ['label' => 'Recht'],
                ['label' => 'Benutzer'],
                ['label' => 'Erstellt'],
                ['label' => 'Zuletzt benutzt'],
                ['label' => 'Aktion'],
            ],
            $rows,
            $this->action(),
            null,
            'Es gibt noch kein Token.'
        );

        $levels = [Tokens::READ => 'Lesen', Tokens::WRITE => 'Schreiben (Inhalte lesen, ändern, veröffentlichen)'];
        if (Auth::isSuperAdmin()) {
            $levels[Tokens::CODE] = 'Schreiben mit Code (auch Inhalte mit [php] und [code])';
        }
        $html .= '<h3 class="form-section-title">Neues Token</h3>' . Html::formOpen($this->action())
            . Form::card(
                Form::section('Name und Recht',
                    Form::field('Name', Html::input('name', '', ['id' => 'name', 'maxlength' => 60, 'autocomplete' => 'off']), [
                        'name' => 'name',
                        'hint' => 'Wofür das Token ist, zum Beispiel „Laptop“. Es handelt in Ihrem Namen (' . Auth::userName() . ').',
                    ])
                    . Form::field('Recht', Html::select('level', array_map('strval', $levels), (string)Tokens::READ, ['id' => 'level']), [
                        'name' => 'level',
                        'hint' => 'Mit „Code“ kann Claude Programmcode auf dem Server ändern, der auf der Website ausgeführt wird. '
                            . 'Nur bei Bedarf vergeben; ein verlorenes Token mit diesem Recht ist ein Zugriff auf den ganzen Server.',
                    ])
                    . Form::field('Design', '<label><input type="checkbox" name="design" value="1"> Template und Stylesheet ändern</label>', [
                        'name' => 'design',
                        'hint' => 'Nur zusammen mit „Schreiben“. Ein fehlerhaftes Template betrifft jede Seite; jede Änderung ist gesichert und lässt sich zurücknehmen.',
                    ])),
                Form::actions('token_create', 'Token erstellen', '')
            )
            . Html::formClose();

        $log = [];
        foreach (Tokens::recent(50) as $entry) {
            $log[] = [
                Html::e(date('d.m.Y H:i', (int)$entry->time)),
                Html::e((string)$entry->token_name),
                Html::e((string)$entry->tool),
                (int)$entry->item > 0 ? '<a href="' . Html::e(Html::url('item', ['edit' => (int)$entry->item])) . '">' . (int)$entry->item . '</a>' : '',
                (int)$entry->ok === 1 ? Components::chip('Ok', 'success') : Components::chip('Abgelehnt', 'danger'),
                (int)$entry->code === 1 ? Components::chip('Code', 'warn') : '',
                Html::e((string)$entry->message),
            ];
        }
        return $html
            . '<h3 class="form-section-title">Protokoll (die letzten 50)</h3>'
            . Components::table(
                [
                    ['label' => 'Zeit'], ['label' => 'Token'], ['label' => 'Werkzeug'], ['label' => 'Inhalt'],
                    ['label' => 'Ergebnis'], ['label' => 'Code'], ['label' => 'Meldung', 'class' => 'cell-title'],
                ],
                $log,
                $this->action(),
                null,
                'Noch nichts geändert.'
            );
    }

    private function secure(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    private function origin(): string
    {
        return ($this->secure() ? 'https://' : 'http://') . (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
}
