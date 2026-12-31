<?php

declare(strict_types=1);

namespace ThreadSafe\Admin;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use ThreadSafe\Api\ApiClientStore;
use ThreadSafe\Api\ApiException;
use ThreadSafe\Api\ApiHolding;
use ThreadSafe\Api\ApiPairing;
use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Web\AgentPairing;
use ThreadSafe\Web\Html;
use ThreadSafe\Web\Response;

/**
 * The section *API* of the System page (docs/PHASE19.md 3.1): the programs that may ask for a backup, as `threadsafe api client` has them.
 */
final class ApiClientController
{
    public function __construct(private readonly Services $services)
    {
    }

    public function section(Context $context): string
    {
        $profiles = $this->profiles();
        try {
            $clients = $this->clients()->all();
        } catch (ApiException $e) {
            return '<h2>API</h2><p class="flash error" role="alert">' . Html::e($e->getMessage()) . '</p>';
        }
        $html = '<h2>API</h2><p class="hint">A client is another program that may ask for a backup of the profiles given to it, such as an application that updates sites. '
            . 'It can not download, delete, restore or change anything. Without a client the addresses below <code>api/</code> do not exist.</p>';

        $rows = '';
        foreach ($clients as $client) {
            $names = array_map(static fn (string $id): string => isset($profiles[$id]) ? $id : "$id (no such profile)", $client->profiles);
            $change = '';
            if ($profiles !== []) {
                $change = '<details class="help plain"><summary>Change profiles</summary><div class="help-body">' . View::form($context, '/system/api/profiles',
                    '<input type="hidden" name="name" value="' . Html::e($client->name) . '"><fieldset><legend>' . Html::e($client->name) . ' may ask about</legend>'
                    . $this->boxes($profiles, $client->profiles) . '</fieldset><button type="submit">Save the profiles of ' . Html::e($client->name) . '</button>') . '</div></details>';
            }
            $rows .= '<tr><td><strong>' . Html::e($client->name) . '</strong></td><td class="profiles">' . Html::e(implode(', ', $names)) . $change . '</td><td><code>'
                . Html::e(AgentPairing::readable(AgentPairing::fingerprint($client->secret))) . '</code></td><td>' . Html::e($client->created) . '</td><td>'
                . View::form($context, '/system/api/remove', '<input type="hidden" name="name" value="' . Html::e($client->name) . '"><button type="submit" class="secondary" aria-label="Remove the client ' . Html::e($client->name) . '">Remove</button>', 'inline')
                . '</td></tr>';
        }
        $html .= View::block($rows === ''
            ? '<p>There is no client.</p>'
            : '<div class="scroll"><table class="clients"><thead><tr><th>Client</th><th>Profiles</th><th>Fingerprint</th><th>Made</th><th>Actions</th></tr></thead><tbody>' . $rows . '</tbody></table></div>');

        if ($profiles === []) {
            return $html . '<p>A client needs a site profile; there is none yet.</p>';
        }
        $boxes = $this->boxes($profiles, []);
        $request = $context->request;
        $address = ($request->https ? 'https' : 'http') . '://' . ($request->header('host') ?? 'YOUR-HOST') . $context->urls->base . '/' . ($context->urls->pretty ? '' : 'index.php/');

        return $html . View::block('<h3>New client</h3>' . View::form($context, '/system/api/add',
            View::field('name', 'Name', 'text', '', ['required' => 'required', 'maxlength' => '40', 'pattern' => '[a-z0-9][a-z0-9_-]*'], 'a-z, 0-9, - and _')
            . '<fieldset><legend>Profiles it may ask about</legend>' . $boxes . '</fieldset>'
            . View::field('url', 'Address of this web interface, as the client reaches it', 'url', $address, ['required' => 'required'])
            . '<button type="submit">Make the client</button>'));
    }

    /**
     * @param array<string, string> $params
     */
    public function add(Context $context, array $params = []): Response
    {
        $name = trim((string) $context->request->post('name'));
        $url = trim((string) $context->request->post('url'));
        $chosen = $this->chosen($context);
        try {
            AgentPairing::checkAddress($url);
            if (parse_url($url, PHP_URL_QUERY) !== null) {
                throw new InvalidArgumentException('The address is that of the web interface, without "?...".');
            }
            $url = rtrim($url, '/') . '/';
            $client = $this->clients()->add($name, $chosen, (new DateTimeImmutable('@' . ($this->services->clock)()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), str_starts_with($url, 'http://'));
            $pairing = ApiPairing::encode($url, $client);
        } catch (InvalidArgumentException | ApiException $e) {
            $context->flash('error', $e->getMessage());

            return $this->back($context);
        }
        $this->services->audit->record('api.client.added', $context->user() ?? '-', $context->request->remoteAddress, ['client' => $client->name, 'profiles' => implode(', ', $client->profiles)]);

        $body = '<p>The client <strong>' . Html::e($client->name) . '</strong> is made. Fingerprint: <code>' . Html::e(AgentPairing::readable(AgentPairing::fingerprint($client->secret))) . '</code></p>'
            . '<p>Its pairing string is shown <strong>this once</strong>. It is as secret as a password: copy it into the client now.</p>'
            . '<div class="field"><label for="pairing">Pairing string</label><textarea id="pairing" rows="5" readonly>' . Html::e($pairing) . '</textarea></div>'
            . (str_starts_with($url, 'http://') ? '<p class="flash warning">The address is not https: the calls of this client are answered unencrypted.</p>' : '')
            . '<p><a class="button" href="' . Html::e($context->urls->to('/system', ['tab' => 'api'])) . '">Done</a></p>';

        return View::page($context, 'New API client', $body, '/system');
    }

    /**
     * @param array<string, string> $params
     */
    public function change(Context $context, array $params = []): Response
    {
        $name = (string) $context->request->post('name');
        try {
            $client = $this->clients()->changeProfiles($name, $this->chosen($context));
            // what it held of a profile that it lost is released: it cannot do that itself any more
            (new ApiHolding($this->services->data, new ProfileStore($this->services->data . '/profiles')))->releaseAll($client, $client->profiles);
            $this->services->audit->record('api.client.changed', $context->user() ?? '-', $context->request->remoteAddress, ['client' => $name, 'profiles' => implode(', ', $client->profiles)]);
            $context->flash('ok', "The profiles of the client \"$name\" are saved. Its pairing stays; let it read the list of profiles again.");
        } catch (ApiException $e) {
            $context->flash('error', $e->getMessage());
        }

        return $this->back($context);
    }

    /**
     * @param array<string, string> $params
     */
    public function remove(Context $context, array $params = []): Response
    {
        $name = (string) $context->request->post('name');
        try {
            $client = $this->clients()->find($name);
            if ($client !== null) {
                // what it held is released first: afterwards nobody could
                (new ApiHolding($this->services->data, new ProfileStore($this->services->data . '/profiles')))->releaseAll($client);
                $this->clients()->remove($name);
                $this->services->audit->record('api.client.removed', $context->user() ?? '-', $context->request->remoteAddress, ['client' => $name]);
                $context->flash('ok', "The client \"$name\" is removed; its pairing no longer works.");
            }
        } catch (ApiException $e) {
            $context->flash('error', $e->getMessage());
        }

        return $this->back($context);
    }

    /**
     * @param array<string, string> $profiles id => name
     * @param list<string>          $ticked
     */
    private function boxes(array $profiles, array $ticked): string
    {
        $boxes = '';
        foreach ($profiles as $id => $name) {
            $boxes .= View::checkbox('profile_' . $id, $name === (string) $id ? (string) $id : "$name ($id)", in_array((string) $id, $ticked, true));
        }

        return $boxes;
    }

    /** @return list<string> the profiles that are ticked in the form */
    private function chosen(Context $context): array
    {
        $chosen = [];
        foreach (array_keys($this->profiles()) as $id) {
            if ($context->request->post('profile_' . $id) !== null) {
                $chosen[] = (string) $id;
            }
        }

        return $chosen;
    }

    private function back(Context $context): Response
    {
        return Response::redirect($context->urls->to('/system', ['tab' => 'api']));
    }

    private function clients(): ApiClientStore
    {
        return new ApiClientStore($this->services->data . '/api-clients.json');
    }

    /** @return array<string, string> id => name */
    private function profiles(): array
    {
        $profiles = [];
        foreach ((new ProfileStore($this->services->data . '/profiles'))->all() as $profile) {
            $profiles[$profile->id] = $profile->name;
        }

        return $profiles;
    }
}
