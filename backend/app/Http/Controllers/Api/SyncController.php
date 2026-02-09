<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Google\Auth\Credentials\ServiceAccountCredentials;

class SyncController extends Controller
{
    protected $projectId;
    protected $accessToken;

    public function __construct()
    {
        $this->projectId = env('FIREBASE_PROJECT_ID', 'garage-simulation');
        $this->accessToken = $this->getAccessToken();
    }

    private function getAccessToken()
    {
        try {
            $credentialsPath = base_path(env('FIREBASE_CREDENTIALS'));
            $credentials = json_decode(file_get_contents($credentialsPath), true);
            
            $scopes = ['https://www.googleapis.com/auth/datastore'];
            
            $serviceAccount = new ServiceAccountCredentials($scopes, $credentials);
            $token = $serviceAccount->fetchAuthToken();
            
            return $token['access_token'] ?? null;
        } catch (\Exception $e) {
            Log::error('Erreur token Firebase: ' . $e->getMessage());
            return null;
        }
    }

    private function firestoreRequest($collection)
    {
        $url = "https://firestore.googleapis.com/v1/projects/{$this->projectId}/databases/(default)/documents/{$collection}";
        
        try {
            $response = Http::withToken($this->accessToken)->get($url);
            
            if ($response->successful()) {
                $data = $response->json();
                return $data['documents'] ?? [];
            }
            
            Log::error('Firestore API Error: ' . $response->body());
            return [];
        } catch (\Exception $e) {
            Log::error('Firestore Request Error: ' . $e->getMessage());
            return [];
        }
    }

    private function parseFirestoreDocument($doc)
    {
        $fields = $doc['fields'] ?? [];
        $parsed = [];
        
        foreach ($fields as $key => $value) {
            if (isset($value['stringValue'])) {
                $parsed[$key] = $value['stringValue'];
            } elseif (isset($value['integerValue'])) {
                $parsed[$key] = (int) $value['integerValue'];
            } elseif (isset($value['doubleValue'])) {
                $parsed[$key] = (float) $value['doubleValue'];
            } elseif (isset($value['booleanValue'])) {
                $parsed[$key] = $value['booleanValue'];
            } elseif (isset($value['timestampValue'])) {
                $parsed[$key] = $value['timestampValue'];
            } elseif (isset($value['nullValue'])) {
                $parsed[$key] = null;
            } elseif (isset($value['arrayValue'])) {
                $parsed[$key] = $this->parseFirestoreArray($value['arrayValue']);
            } elseif (isset($value['mapValue'])) {
                $parsed[$key] = $this->parseFirestoreMap($value['mapValue']);
            }
        }
        
        return $parsed;
    }

    private function parseFirestoreArray($arrayValue)
    {
        $result = [];
        $values = $arrayValue['values'] ?? [];
        
        foreach ($values as $value) {
            if (isset($value['mapValue'])) {
                $result[] = $this->parseFirestoreMap($value['mapValue']);
            } elseif (isset($value['stringValue'])) {
                $result[] = $value['stringValue'];
            } elseif (isset($value['integerValue'])) {
                $result[] = (int) $value['integerValue'];
            }
        }
        
        return $result;
    }

    private function parseFirestoreMap($mapValue)
    {
        $fields = $mapValue['fields'] ?? [];
        $result = [];
        
        foreach ($fields as $key => $value) {
            if (isset($value['stringValue'])) {
                $result[$key] = $value['stringValue'];
            } elseif (isset($value['integerValue'])) {
                $result[$key] = (int) $value['integerValue'];
            } elseif (isset($value['doubleValue'])) {
                $result[$key] = (float) $value['doubleValue'];
            }
        }
        
        return $result;
    }

    public function syncFromFirebase()
    {
        try {
            if (!$this->accessToken) {
                return response()->json([
                    'success' => false,
                    'message' => 'Impossible de générer le token d\'authentification'
                ], 500);
            }

            DB::beginTransaction();

            $this->syncClients();
            $this->syncVoitures();
            $this->syncInterventions();
            $this->syncStatuts();
            $this->syncSlots();
            $this->syncReparations();
            $this->syncPaiements();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Synchronisation réussie'
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();
            
            return response()->json([
                'success' => false,
                'message' => 'Erreur de synchronisation',
                'error' => $e->getMessage(),
                'line' => $e->getLine()
            ], 500);
        }
    }

    private function syncClients()
    {
        $documents = $this->firestoreRequest('clients');
        
        foreach ($documents as $doc) {
            $data = $this->parseFirestoreDocument($doc);
            $id = basename($doc['name']);
            
            DB::table('t_client')->updateOrInsert(
                ['firebase_uid' => $id],
                [
                    'nom' => $data['nom'] ?? '',
                    'email' => $data['email'] ?? '',
                    'firebase_uid' => $id,
                    'fcm_token' => $data['fcm_token'] ?? null,
                    'date_creation' => isset($data['date_creation']) 
                        ? date('Y-m-d H:i:s', strtotime($data['date_creation']))
                        : now()
                ]
            );
        }
    }

    private function syncVoitures()
    {
        $documents = $this->firestoreRequest('voitures');
        
        foreach ($documents as $doc) {
            $data = $this->parseFirestoreDocument($doc);
            
            $client = DB::table('t_client')
                ->where('firebase_uid', $data['id_client'] ?? '')
                ->first();

            if ($client) {
                DB::table('t_voiture')->updateOrInsert(
                    ['immatriculation' => $data['immatriculation']],
                    [
                        'modele' => $data['modele'] ?? '',
                        'immatriculation' => $data['immatriculation'] ?? '',
                        'id_client' => $client->id_client,
                        'date_creation' => isset($data['date_creation']) 
                            ? date('Y-m-d H:i:s', strtotime($data['date_creation']))
                            : now()
                    ]
                );
            }
        }
    }

    private function syncInterventions()
    {
        if (!$this->accessToken) {
            Log::error('❌ Pas de token');
            return;
        }
        
        // 1. PostgreSQL → Firebase
        $interventionsPostgres = DB::table('t_intervention')->get();
        
        foreach ($interventionsPostgres as $intervention) {
            $this->pushInterventionToFirebase($intervention);
        }
        
        // 2. Firebase → PostgreSQL (avec gestion de la casse)
        $documents = $this->firestoreRequest('interventions');
        
        foreach ($documents as $doc) {
            $data = $this->parseFirestoreDocument($doc);
            
            // Chercher si une intervention avec le même nom existe (insensible à la casse)
            $existing = DB::table('t_intervention')
                ->whereRaw('LOWER(nom) = ?', [strtolower($data['nom'])])
                ->first();
            
            if ($existing) {
                // Mettre à jour l'existante
                DB::table('t_intervention')
                    ->where('id_intervention', $existing->id_intervention)
                    ->update([
                        'nom' => $data['nom'],  // Garder le nom de Firebase
                        'duree_secondes' => $data['duree_secondes'] ?? 0,
                        'prix' => $data['prix'] ?? 0
                    ]);
            } else {
                // Créer une nouvelle
                DB::table('t_intervention')->insert([
                    'nom' => $data['nom'] ?? '',
                    'duree_secondes' => $data['duree_secondes'] ?? 0,
                    'prix' => $data['prix'] ?? 0
                ]);
            }
        }
    }
    private function pushInterventionToFirebase($intervention)
    {
        $url = "https://firestore.googleapis.com/v1/projects/{$this->projectId}/databases/(default)/documents/interventions";
        
        // Convertir le prix DECIMAL en INTEGER
        $prixEntier = (int) $intervention->prix;
        
        $firestoreData = [
            'fields' => [
                'nom' => ['stringValue' => $intervention->nom],
                'duree_secondes' => ['integerValue' => (string) $intervention->duree_secondes],
                'prix' => ['integerValue' => (string) $prixEntier]
            ]
        ];
        
        try {
            // Chercher l'intervention dans Firebase (insensible à la casse)
            $allInterventions = $this->firestoreRequest('interventions');
            $existingDocId = null;
            
            foreach ($allInterventions as $doc) {
                $docId = basename($doc['name']);
                $data = $this->parseFirestoreDocument($doc);
                
                // Comparaison insensible à la casse
                if (strcasecmp($data['nom'] ?? '', $intervention->nom) === 0) {
                    $existingDocId = $docId;
                    break;
                }
            }
            
            if ($existingDocId) {
                // Document existe, on fait un PATCH
                Log::info("✏️ Mise à jour intervention: {$intervention->nom} → {$existingDocId}");
                $checkUrl = "https://firestore.googleapis.com/v1/projects/{$this->projectId}/databases/(default)/documents/interventions/{$existingDocId}";
                $response = Http::withToken($this->accessToken)
                    ->patch($checkUrl . '?updateMask.fieldPaths=nom&updateMask.fieldPaths=duree_secondes&updateMask.fieldPaths=prix', $firestoreData);
            } else {
                // Document n'existe pas, on crée
                Log::info("➕ Création intervention: {$intervention->nom}");
                $createUrl = $url . '?documentId=' . urlencode($intervention->nom);
                $response = Http::withToken($this->accessToken)
                    ->post($createUrl, $firestoreData);
            }
            
            if ($response->successful()) {
                Log::info('✅ Intervention synchronisée');
            } else {
                Log::error('❌ Erreur Firebase API', [
                    'status' => $response->status(),
                    'body' => $response->body()
                ]);
            }
            
        } catch (\Exception $e) {
            Log::error('❌ Exception: ' . $e->getMessage());
        }
    }

    private function syncStatuts()
    {
        $documents = $this->firestoreRequest('statuts');
        
        foreach ($documents as $doc) {
            $id = basename($doc['name']);
            
            DB::table('t_status')->updateOrInsert(
                ['nom' => $id],
                ['nom' => $id]
            );
        }
    }

    private function syncSlots()
    {
        $documents = $this->firestoreRequest('slots');
        
        foreach ($documents as $doc) {
            $data = $this->parseFirestoreDocument($doc);
            
            DB::table('t_slot')->updateOrInsert(
                ['nom' => $data['nom']],
                [
                    'nom' => $data['nom'] ?? '',
                    'type' => $data['type'] ?? 'reparation'
                ]
            );
        }
    }

    private function syncReparations()
    {
        $documents = $this->firestoreRequest('reparations');
        
        foreach ($documents as $doc) {
            $data = $this->parseFirestoreDocument($doc);
            $repId = basename($doc['name']);
            
            $voiture = DB::table('t_voiture')
                ->join('t_client', 't_voiture.id_client', '=', 't_client.id_client')
                ->where('t_client.firebase_uid', $data['id_client'] ?? '')
                ->select('t_voiture.id_voiture')
                ->first();

            if ($voiture) {
                $dateCreation = isset($data['date_creation']) 
                    ? date('Y-m-d H:i:s', strtotime($data['date_creation']))
                    : now();

                $existingRep = DB::table('t_reparation')
                    ->where('id_voiture', $voiture->id_voiture)
                    ->where('date_creation', $dateCreation)
                    ->first();

                if (!$existingRep) {
                    $idReparation = DB::table('t_reparation')->insertGetId([
                                    'id_voiture' => $voiture->id_voiture,
                                    'date_creation' => $dateCreation,
                                    'date_fin' => isset($data['date_fin']) && $data['date_fin'] 
                                        ? date('Y-m-d H:i:s', strtotime($data['date_fin']))
                                        : null
                                ], 'id_reparation');

                    if (isset($data['interventions']) && is_array($data['interventions'])) {
                        foreach ($data['interventions'] as $inter) {
                            $interventionDb = DB::table('t_intervention')
                                ->where('nom', $inter['nom'])
                                ->first();

                            if ($interventionDb) {
                                $statusDb = DB::table('t_status')
                                    ->where('nom', 'en_attente')
                                    ->first();

                                DB::table('t_reparation_intervention')->insert([
                                    'id_reparation' => $idReparation,
                                    'id_intervention' => $interventionDb->id_intervention,
                                    'id_status' => $statusDb->id_status ?? 1,
                                    'date_debut' => null,
                                    'date_fin' => null,
                                    'date_modification_status' => now()
                                ]);
                            }
                        }
                    }

                    $statusDocs = $this->firestoreRequest('reparation_status');
                    foreach ($statusDocs as $statusDoc) {
                        $statusData = $this->parseFirestoreDocument($statusDoc);
                        
                        if (($statusData['id_reparation'] ?? '') === $repId) {
                            $statusDb = DB::table('t_status')
                                ->where('nom', $statusData['status'] ?? '')
                                ->first();

                            if ($statusDb) {
                                DB::table('t_reparation_status')->insert([
                                    'id_reparation' => $idReparation,
                                    'id_status' => $statusDb->id_status,
                                    'date_modification' => isset($statusData['date_modification']) 
                                        ? date('Y-m-d H:i:s', strtotime($statusData['date_modification']))
                                        : now()
                                ]);
                            }
                        }
                    }
                }
            }
        }
    }

    private function syncPaiements()
    {
        $documents = $this->firestoreRequest('paiements');
        
        foreach ($documents as $doc) {
            $data = $this->parseFirestoreDocument($doc);
            
            if (($data['status'] ?? '') === 'validee') {
                $reparation = DB::table('t_reparation')
                    ->join('t_voiture', 't_reparation.id_voiture', '=', 't_voiture.id_voiture')
                    ->join('t_client', 't_voiture.id_client', '=', 't_client.id_client')
                    ->where('t_client.firebase_uid', $data['id_client'] ?? '')
                    ->select('t_reparation.id_reparation')
                    ->first();

                if ($reparation) {
                    $existingPayment = DB::table('t_paiement')
                        ->where('id_reparation', $reparation->id_reparation)
                        ->where('montant', $data['montant'] ?? 0)
                        ->first();

                    if (!$existingPayment) {
                        DB::table('t_paiement')->insert([
                            'id_reparation' => $reparation->id_reparation,
                            'montant' => $data['montant'] ?? 0,
                            'date_paiement' => isset($data['date_paiement']) 
                                ? date('Y-m-d H:i:s', strtotime($data['date_paiement']))
                                : now()
                        ]);
                    }
                }
            }
        }
    }
}