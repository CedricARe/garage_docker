<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Kreait\Firebase\Auth as FirebaseAuth;
use App\Models\Client;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class VoitureController extends Controller
{
    public function getByClient($id)
    {
        $voitures = DB::table('t_voiture')
            ->where('id_client', $id)
            ->select('id_voiture', 'modele', 'immatriculation')
            ->get();

        return response()->json($voitures);
    }
}
