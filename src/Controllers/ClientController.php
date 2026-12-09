<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\ClientService;

/** A client's own page: its companies and its admins. For client admins and super admins. */
final class ClientController extends Controller
{
    private function client(Request $r): array
    {
        $user = Auth::require();
        $client = ClientService::find($this->intParam($r, 'id'));
        if (!$client || (!$user['is_super_admin'] && !ClientService::isAdmin((int) $user['id'], (int) $client['id']))) {
            throw new HttpException(404);
        }
        return $client;
    }

    public function show(Request $r): Response
    {
        $client = $this->client($r);
        return $this->view('client/show', [
            'client' => $client,
            'companies' => ClientService::companies((int) $client['id']),
            'users' => ClientService::users((int) $client['id']),
        ]);
    }

    public function invite(Request $r): Response
    {
        $client = $this->client($r);
        ClientService::invite((int) $client['id'], (string) $r->input('email', ''));
        $this->flash('members.invited');
        return $this->redirect('clients/' . $client['id']);
    }

    public function removeUser(Request $r): Response
    {
        $client = $this->client($r);
        ClientService::removeUser((int) $client['id'], $this->intParam($r, 'uid'));
        $this->flash('members.removed');
        return $this->redirect('clients/' . $client['id']);
    }
}
