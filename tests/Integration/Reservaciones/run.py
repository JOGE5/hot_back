import concurrent.futures,json,uuid,urllib.request,urllib.error
from pathlib import Path
ROOT=Path(__file__).parent
RESULTS=[]
def request(**data):
 port=data.pop('_port',38136)
 req=urllib.request.Request(f'http://127.0.0.1:{port}',data=json.dumps(data).encode(),headers={'Content-Type':'application/json'})
 try:
  with urllib.request.urlopen(req,timeout=40) as f:return {'status':f.status,**json.load(f)}
 except urllib.error.HTTPError as e:return {'status':e.code,**json.load(e)}
def reset():
 r=request(_mode='reset');assert r['status']==200,r

def payload(user=0,room=1,start='2027-02-10',end='2027-02-20',**extra):
 return dict(_user=user,habitacion_id=room,fecha_entrada=start,fecha_salida=end,cantidad_personas=1,**extra)
def panel(user=0,**extra):
 extra.setdefault('estado_pago','Pendiente')
 return payload(user,_mode='panel',huesped_id=user+1,**extra)
def pair(a,b,gate='room'):
 token=uuid.uuid4().hex
 for port,data in zip([38136,38137],[a,b]):data.update(_port=port,_barrier=token,_gate=gate,_hold_ms=250)
 with concurrent.futures.ThreadPoolExecutor(2) as ex:return list(ex.map(lambda x:request(**x),[a,b]))
def record(name,responses):
 row={'scenario':name,'responses':responses,'database':request(_mode='inspect')['result']}
 RESULTS.append(row);(ROOT/'results.json').write_text(json.dumps(RESULTS,indent=2,ensure_ascii=False))
 print(name,[r['status'] for r in responses],row['database']['blocking'],flush=True)
if __name__=='__main__':
 reset();record('parallel-server-probe',pair({'_mode':'probe'},{'_mode':'probe'},gate='probe'))
 for name,left,right in [('api-api',payload,lambda:payload(1)),('panel-panel',panel,lambda:panel(1)),('api-panel',payload,lambda:panel(1))]:
  for i in range(10):
   reset();record(f'{name}-{i+1}',pair(left(),right()))
 for i in range(10):
  reset();a=request(**payload(start='2027-01-01',end='2027-01-05'));b=request(**payload(1,start='2027-03-01',end='2027-03-05'))
  c=[dict(_user=u,_path=f"/api/huesped/reservaciones/{r['result']['id']}/posponer",_verb='PATCH',fecha_entrada='2027-02-10',fecha_salida='2027-02-20') for u,r in enumerate([a,b])]
  record(f'postpone-race-{i+1}',pair(*c))
 for name,build in [('api-replay',payload),('panel-replay',panel)]:
  for i in range(5):
   reset();key=str(uuid.uuid4());a=build();b=build();a['_operation']=b['_operation']=key
   record(f'{name}-{i+1}',pair(a,b,gate='request'))
   record(f'{name}-sequential-{i+1}',[request(**build(_operation=key))])
 for name,s,e in [('exact-repeat','2027-02-10','2027-02-20'),('partial-start','2027-02-05','2027-02-15'),('partial-end','2027-02-15','2027-02-25'),('inside','2027-02-12','2027-02-18'),('contains','2027-02-05','2027-02-25'),('checkout-day','2027-02-20','2027-02-25'),('one-day-gap','2027-02-21','2027-02-25'),('two-day-gap','2027-02-22','2027-02-25')]:
  reset();record(name,[request(**payload()),request(**payload(1,start=s,end=e))])
 reset();record('different-rooms',[request(**payload()),request(**payload(1,room=2))])
 reset();a=request(**payload());record('cancel-rebook',[a,request(_path=f"/api/huesped/reservaciones/{a['result']['id']}/cancelar",_verb='PATCH'),request(**payload(1))])
 reset();key=str(uuid.uuid4());a=request(**payload(_operation=key));record('api-key-payload-mismatch',[a,request(**payload(start='2027-04-01',end='2027-04-05',_operation=key))])
 reset();key=str(uuid.uuid4());a=request(**panel(_operation=key));record('panel-key-payload-mismatch',[a,request(**panel(start='2027-04-01',end='2027-04-05',_operation=key))])
 reset();record('panel-payment-failure',[request(**panel(estado_pago='Confirmado',_fail_pago=True))])
 reset();record('panel-paid-success',[request(**panel(estado_pago='Confirmado'))])
 reset();a=request(**payload());request(_path=f"/api/huesped/reservaciones/{a['result']['id']}/cancelar",_verb='PATCH');b=request(**payload(1));record('payment-reactivation-conflict',[a,b,request(_mode='payment',id=a['result']['id'])])
