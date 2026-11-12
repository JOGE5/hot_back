import json,subprocess,uuid
from pathlib import Path
from run import request,reset,payload,panel,pair
ROOT=Path(__file__).parent
RESULTS=[]
def record(name,responses):
 row={'scenario':name,'responses':responses,'database':request(_mode='inspect')['result']}
 RESULTS.append(row);(ROOT/'results-extra.json').write_text(json.dumps(RESULTS,indent=2,ensure_ascii=False));print(name,[x['status'] for x in responses],row['database']['blocking'],flush=True)
def fixture(code):
 subprocess.run(['php','-r','require "tests/Integration/Reservaciones/bootstrap.php"; '+code],check=True,capture_output=True)
for name,first,second,cancel in [
 ('panel-edit-dates',payload(start='2027-01-01',end='2027-01-05'),payload(1),False),
 ('panel-edit-room',payload(room=2),payload(1),False),
 ('panel-edit-state',payload(),payload(1),True)]:
 reset();a=request(**first)
 if cancel:request(_path=f"/api/huesped/reservaciones/{a['result']['id']}/cancelar",_verb='PATCH')
 b=request(**second);edit=panel(_id=a['result']['id']);
 if cancel:edit.update(estado_pago='Confirmado',estado_reservacion='Confirmada')
 record(name,[a,b,request(**edit)])
for i in range(5):
 reset();a=request(**payload(start='2027-01-01',end='2027-01-05'));b=request(**payload(1,room=2,start='2027-03-01',end='2027-03-05'))
 left=panel(start='2027-01-01',end='2027-01-05',room=2,_id=a['result']['id']);right=panel(1,start='2027-03-01',end='2027-03-05',room=1,_id=b['result']['id'])
 record(f'panel-room-change-order-{i+1}',pair(left,right))
for i in range(5):
 reset();a=request(**payload(start='2027-01-01',end='2027-01-05'));b=request(**payload(1,start='2027-03-01',end='2027-03-05'))
 record(f'panel-edit-race-{i+1}',pair(panel(_id=a['result']['id']),panel(1,_id=b['result']['id'])))
for state in ['Pendiente de pago','Confirmada','En estadía','Cancelada','Finalizada']:
 reset();a=request(**payload());fixture(f'App\\Models\\Reservacion::whereKey(1)->update(["estado_reservacion"=>"{state}"]);')
 record('state-'+state,[a,request(**payload(1))])
for name,end in [('earlier-one-day-gap','2027-02-09'),('earlier-two-day-gap','2027-02-08')]:
 reset();record(name,[request(**payload()),request(**payload(1,start='2027-02-01',end=end))])
reset();record('api-keyless-double',pair(payload(_without_key=True),payload(_without_key=True),gate='request'))
reset();a=request(**payload(_without_key=True));c=request(_path=f"/api/huesped/reservaciones/{a['result']['id']}/cancelar",_verb='PATCH');record('api-keyless-cancel-rebook',[a,c,request(**payload(_without_key=True))])
reset();key=str(uuid.uuid4());a=request(**payload(_operation=key));c=request(_path=f"/api/huesped/reservaciones/{a['result']['id']}/cancelar",_verb='PATCH');record('explicit-key-replay-after-cancel',[a,c,request(**payload(_operation=key))])
reset();key=str(uuid.uuid4());a=request(**panel(estado_pago='Confirmado',_fail_pago=True,_operation=key));record('payment-failure-retry',[a,request(**panel(estado_pago='Confirmado',_operation=key))])
reset();key=str(uuid.uuid4());a=panel(estado_pago='Confirmado',_operation=key);b=dict(a);record('paid-panel-replay',pair(a,b,gate='request'))
# Mandatory relationship storage error, raised only in this isolated request.
reset();companion={'nombre':'Diagnostic companion','tipo_documento':'CI','documento':'TEMP-ONLY','nacionalidad':'Bolivia','fecha_nacimiento':'1995-01-01','edad':31}
record('panel-companion-success',[request(**panel(acompanantes=[companion]))])

reset();record('panel-companion-failure',[request(**panel(estado_pago='Confirmado',acompanantes=[companion],_fail_companion=True))])

reset();a=request(**payload());request(_path=f"/api/huesped/reservaciones/{a['result']['id']}/cancelar",_verb='PATCH');b=request(**payload(1));record('service-state-reactivation-conflict',[a,b,request(_mode='service-update',id=a['result']['id'],changes={'estado_reservacion':'Confirmada','estado_pago':'Confirmado','metodo_pago':'Efectivo'})])
reset();a=request(**payload());record('service-stale-status',[a,request(_mode='service-update',id=a['result']['id'],_stale_status='Cancelada',changes={'fecha_entrada':'2027-04-01','fecha_salida':'2027-04-05'})])
reset();a=request(**payload());request(_path=f"/api/huesped/reservaciones/{a['result']['id']}/cancelar",_verb='PATCH');record('payment-reactivation-free',[a,request(_mode='payment',id=a['result']['id'])])

reset();record('deadlock-exception-exhaustion-injected',[request(_mode='retry-exhaustion')])
