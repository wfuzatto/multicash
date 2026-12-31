<?php
declare(strict_types=1);

function integrationContracts(): array
{
    $str = static fn(int $max) => ['type'=>'string','maxLength'=>$max];
    $id = ['type'=>'integer','minimum'=>1];
    $money = ['type'=>'integer','minimum'=>1,'maximum'=>999999999,'description'=>'Valor em centavos de real.'];
    $date = ['type'=>'string','format'=>'date','description'=>'Data AAAA-MM-DD.'];
    $customer = ['type'=>'object','additionalProperties'=>false,'properties'=>['external_id'=>$str(120),'name'=>$str(120),'cpf'=>$str(20),
        'email'=>['type'=>'string','format'=>'email','maxLength'=>254],'phone'=>$str(30)],'required'=>['external_id']];
    $object = static fn(array $properties, array $required) => ['type'=>'object','additionalProperties'=>false,'properties'=>$properties,'required'=>$required];
    $ref = ['customer_id'=>$id,'customer'=>$customer];
    $withCustomer = static fn(array $schema) => $schema + ['anyOf'=>[['required'=>['customer_id']],['required'=>['customer']]]];
    return [
        'customer'=>['scope'=>'customer:write','title'=>'Sincronizar cliente','description'=>'Cria ou atualiza pelo identificador externo. Alterar um contato remove a autorização daquele canal.',
            'schema'=>$customer,'example'=>['external_id'=>'desbravador:123','name'=>'Cliente Exemplo','email'=>'cliente@example.com']],
        'reservation'=>['scope'=>'reservation:write','title'=>'Sincronizar reserva','description'=>'Atualiza a reserva pelo identificador externo. Sincronize também cancelamentos.',
            'schema'=>$withCustomer($object(['external_id'=>$str(120),'arrival_date'=>$date,
                'status'=>['type'=>'string','enum'=>['confirmed','cancelled','checked_in','checked_out']]] + $ref, ['external_id','arrival_date','status'])),
            'example'=>['external_id'=>'reserva:123','customer_id'=>1,'arrival_date'=>'2026-12-17','status'=>'confirmed']],
        'checkout'=>['scope'=>'checkout:write','title'=>'Registrar checkout','description'=>'Sincronize a reserva com o titular antes do checkout. Envie o total consolidado de todos os quartos uma vez. O crédito pertence ao titular cadastrado na reserva.',
            'schema'=>$object(['status'=>['type'=>'string','enum'=>['checked_out']],'stay_id'=>$str(120),
                'total_cents'=>$money,'stay_type'=>$str(80),'checkout_date'=>$date,'campaign_id'=>$id,
                'arrival_date'=>$date,'reservation_external_id'=>$str(120)] + $ref,
                ['status','stay_id','total_cents','stay_type','checkout_date','reservation_external_id']),
            'example'=>['status'=>'checked_out','stay_id'=>'estadia:123','reservation_external_id'=>'reserva:123','total_cents'=>100000,
                'stay_type'=>'Hospedagem','checkout_date'=>'2026-12-17']],
        'review'=>['scope'=>'review:write','title'=>'Sincronizar avaliação','description'=>'Insere ou atualiza pela combinação de origem e identificador externo.',
            'schema'=>$object(['source'=>$str(80),'external_id'=>$str(120),'review_date'=>$date,
                'rating'=>['type'=>'number','minimum'=>0,'maximum'=>10],'rating_scale'=>['type'=>'integer','enum'=>[5,10]],'body'=>$str(5000)],
                ['source','external_id','review_date','rating']),
            'example'=>['source'=>'Desbravador','external_id'=>'avaliacao:123','review_date'=>'2026-12-17','rating'=>4,'rating_scale'=>5,'body'=>'Ótima estadia.']],
        'balance'=>['scope'=>'balance:read','title'=>'Consultar saldo','description'=>'Consulta saldo de cashback em centavos e pontos do cliente.',
            'schema'=>$object(['customer_id'=>$id],['customer_id']),'example'=>['customer_id'=>1]],
        'redeem'=>['scope'=>'redeem:write','title'=>'Utilizar cashback','description'=>'Debita saldo. Use um request_id estável para repetir a mesma operação com segurança.',
            'schema'=>$object(['customer_id'=>$id,'cashback_cents'=>$money,'purchase_cents'=>$money,'reference'=>$str(120),
                'request_id'=>$str(150)],['customer_id','cashback_cents','purchase_cents','reference','request_id']),
            'example'=>['customer_id'=>1,'cashback_cents'=>1000,'purchase_cents'=>10000,'reference'=>'Compra 123','request_id'=>'compra:123']],
        'validate'=>['scope'=>'integration:validate','title'=>'Validar dados de integração',
            'description'=>'Verifica a estrutura do JSON sem gravar dados. Exige também a permissão da operação informada. Regras de negócio e registros existentes são verificados somente no envio.',
            'schema'=>$object(['action'=>['type'=>'string','enum'=>['customer','reservation','checkout','review','balance','redeem']],
                'payload'=>['type'=>'object','description'=>'Dados da operação a validar.']], ['action','payload']),
            'example'=>['action'=>'checkout','payload'=>['status'=>'checked_out','stay_id'=>'estadia:123','customer_id'=>1,
                'total_cents'=>100000,'stay_type'=>'Hospedagem','checkout_date'=>'2026-12-17']]]
    ];
}

function integrationScopes(): array
{
    $scopes = [];
    foreach (integrationContracts() as $contract) $scopes[$contract['scope']] = $contract['title'];
    return $scopes;
}
