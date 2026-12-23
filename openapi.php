<?php
declare(strict_types=1);
require_once __DIR__ . '/app/integration_contract.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); header('Allow: GET'); exit; }
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=300');
$paths = [];
foreach (integrationContracts() as $action => $contract) {
    $paths['/api.php/' . $action] = ['post'=>['operationId'=>'cashplus_' . $action,'summary'=>$contract['title'],
        'description'=>$contract['description'],'x-required-scope'=>$contract['scope'],
        'security'=>[['bearerAuth'=>[]]],'requestBody'=>['required'=>true,'content'=>['application/json'=>[
            'schema'=>$contract['schema'],'example'=>$contract['example']]]],
        'responses'=>['200'=>['description'=>'Operação concluída.','content'=>['application/json'=>['schema'=>['type'=>'object']]]],
            '400'=>['description'=>'JSON inválido.'],'401'=>['description'=>'Token inválido ou revogado.'],
            '403'=>['description'=>'Permissão ou plano insuficiente.'],'413'=>['description'=>'Corpo muito grande.'],
            '415'=>['description'=>'Content-Type inválido.'],'422'=>['description'=>'Dados inválidos ou conflito.'],
            '500'=>['description'=>'Falha interna.']]]];
}
echo json_encode(['openapi'=>'3.1.0','info'=>['title'=>'Multicash Integration API','version'=>'1.0.0',
    'description'=>'API por hotel. Use um token de integração com os escopos necessários.'],
    'servers'=>[['url'=>'./']],'paths'=>$paths,'components'=>['securitySchemes'=>['bearerAuth'=>['type'=>'http','scheme'=>'bearer']]]],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
