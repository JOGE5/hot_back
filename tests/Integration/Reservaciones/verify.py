import json
from datetime import datetime,timedelta
from pathlib import Path
root=Path(__file__).parent
rows=json.loads((root/'results.json').read_text());checks=[]
def check(ok,label):
 assert ok,label
 checks.append(label)
def statuses(r):return sorted(x['status'] for x in r['responses'])
for row in rows:
 name=row['scenario'];response=row['responses'];db=row['database']
 active=[x for x in db['rows'] if x['estado_reservacion'] in ['Pendiente de pago','Confirmada','En estadía']]
 for i,a in enumerate(active):
  for b in active[i+1:]:
   if a['habitacion_id']!=b['habitacion_id']:continue
   parse=lambda value:datetime.fromisoformat(value.replace('Z','+00:00'))
   overlap=parse(a['fecha_entrada'])<parse(b['fecha_salida'])+timedelta(days=2) and parse(b['fecha_entrada'])<parse(a['fecha_salida'])+timedelta(days=2)
   check(not overlap,name+' no blocking interval collision')
 if name.startswith(('api-api-','panel-panel-','api-panel-')):
  check(statuses(row)==[201,422] and db['blocking']==1 and len(db['rows'])==1,name+' one winner')
 if name.startswith('postpone-race-'):
  check(statuses(row)==[200,422] and len(db['rows'])==2,name+' one move')
  dest=[x for x in active if x['fecha_entrada'].startswith('2027-02-10')];check(len(dest)==1,name+' exactly one destination')
  other=next(x for x in active if x not in dest);expected='2027-01-01' if other['huesped_id']==1 else '2027-03-01'
  check(other['fecha_entrada'].startswith(expected),name+' loser retained original period')
 if name.startswith(('api-replay-','panel-replay-')):
  check(all(x['status']==201 for x in response) and len(db['rows'])==1 and db['requests']==1,name+' idempotency')
  check(all(x['result']['id']==db['rows'][0]['id'] for x in response),name+' same result id')
 if len(response)==2 and name.startswith(('api-api-','panel-panel-','api-panel-','postpone-race-','api-replay-','panel-replay-','parallel-server-probe')):
  a,b=[x['meta'] for x in response]
  check(a['pid']!=b['pid'] and a['connection']!=b['connection'] and max(a['start'],b['start'])<min(a['end'],b['end']),name+' independent parallel requests')
  if name.startswith(('api-api-','panel-panel-','api-panel-','postpone-race-')):
   waits=[q['ms'] for x in response for q in x['meta']['sql'] if 'from `habitaciones`' in q['query'] and 'for update' in q['query']]
   check(max(waits)>=200,name+' actual lock contention')
 if name in ['exact-repeat','partial-start','partial-end','inside','contains','checkout-day','one-day-gap','api-key-payload-mismatch','panel-key-payload-mismatch']:
  check(statuses(row)==[201,422],name+' rejected')
 if name in ['two-day-gap','different-rooms']:check(statuses(row)==[201,201] and db['blocking']==2,name+' allowed')
 if name=='panel-payment-failure':check(statuses(row)==[500] and len(db['rows'])==0 and db['payments']==0 and db['requests']==0,name+' full rollback')
 elif name=='payment-reactivation-conflict':check(statuses(row)==[201,201,422] and db['payments']==0 and db['blocking']==1,name+' rollback')
 else:check(500 not in statuses(row),name+' no unexpected 500')
 if name=='panel-paid-success':check(db['payments']==1 and db['blocking']==1 and db['rows'][0]['estado_pago']=='Confirmado',name+' linked payment')

extra=json.loads((root/'results-extra.json').read_text())
for row in extra:
 name=row['scenario'];res=row['responses'];db=row['database']
 active=[x for x in db['rows'] if x['estado_reservacion'] in ['Pendiente de pago','Confirmada','En estadía']]
 for i,a in enumerate(active):
  for b in active[i+1:]:
   parse=lambda v:datetime.fromisoformat(v.replace('Z','+00:00'))
   check(a['habitacion_id']!=b['habitacion_id'] or parse(a['fecha_entrada'])>=parse(b['fecha_salida'])+timedelta(days=2) or parse(b['fecha_entrada'])>=parse(a['fecha_salida'])+timedelta(days=2),name+' no interval collision')
 if name.startswith('panel-edit-') and not name.startswith('panel-edit-race-'):
  check([x['status'] for x in res]==[201,201,422],name+' rejected edit')
 if name.startswith('panel-room-change-order-'):
  check(statuses(row)==[201,201] and [(x['id'],x['habitacion_id']) for x in db['rows']]==[(1,2),(2,1)],name+' successful room changes')
  check(all([int(i) for i in x['meta']['room_ids'][:2]]==[1,2] for x in res),name+' ascending lock order')
 if name.startswith('panel-edit-race-'):
  check(statuses(row)==[201,422] and len([x for x in active if x['fecha_entrada'].startswith('2027-02-10')])==1,name+' one move')
 if name.startswith(('panel-edit-race-','panel-room-change-order-')) or name in ['api-keyless-double','paid-panel-replay']:
  a,b=[x['meta'] for x in res];check(a['pid']!=b['pid'] and a['connection']!=b['connection'] and max(a['start'],b['start'])<min(a['end'],b['end']),name+' independent parallel requests')
 if name in ['state-Pendiente de pago','state-Confirmada','state-En estadía','earlier-one-day-gap']:
  check(statuses(row)==[201,422],name+' blocks')
 if name in ['state-Cancelada','state-Finalizada','earlier-two-day-gap']:
  check(statuses(row)==[201,201],name+' releases or permits')
 if name in ['api-keyless-double','paid-panel-replay']:
  check(statuses(row)==[201,201] and len(db['rows'])==1 and res[0]['result']['id']==res[1]['result']['id'],name+' idempotent')
 if name=='paid-panel-replay':check(db['payments']==1,name+' no duplicate payment')
 if name=='api-keyless-cancel-rebook':check([x['status'] for x in res]==[201,200,201] and res[0]['result']['id']!=res[2]['result']['id'] and db['blocking']==1,name+' legitimate new booking')
 if name=='explicit-key-replay-after-cancel':check([x['status'] for x in res]==[201,200,201] and res[0]['result']['id']==res[2]['result']['id'] and len(db['rows'])==1 and db['blocking']==0,name+' permanent operation identity')
 if name=='payment-failure-retry':check([x['status'] for x in res]==[500,201] and len(db['rows'])==1 and db['payments']==1 and db['requests']==1,name+' retry after rollback')
 elif name=='panel-companion-failure':check(statuses(row)==[500] and not db['rows'] and db['payments']==0 and db['companions']==0 and db['requests']==0,name+' full rollback')
 else:check(500 not in statuses(row),name+' no unexpected 500')
 if name=='panel-companion-success':check(statuses(row)==[201] and len(db['rows'])==1 and db['companions']==1,name+' persisted exactly one companion')
 if name=='service-state-reactivation-conflict':check([x['status'] for x in res]==[201,201,422] and db['payments']==0 and db['blocking']==1,name+' service guards state')
 if name=='service-stale-status':check([x['status'] for x in res]==[201,422] and db['rows'][0]['estado_reservacion']=='Cancelada' and db['rows'][0]['fecha_entrada'].startswith('2027-02-10'),name+' stale state rejected')
 if name=='deadlock-exception-exhaustion-injected':check(statuses(row)==[422] and res[0]['meta']['attempts']==3 and not db['rows'],name+' three attempts and controlled rejection')
 if name=='payment-reactivation-free':check([x['status'] for x in res]==[201,200] and db['payments']==1 and db['rows'][0]['estado_reservacion']=='Confirmada',name+' original allowed transition preserved')

(root/'verification.json').write_text(json.dumps({'main_scenarios':len(rows),'extra_scenarios':len(extra),'passed':len(checks),'checks':checks},indent=2,ensure_ascii=False))
print(f'{len(rows)+len(extra)} scenarios, {len(checks)} checks passed')
