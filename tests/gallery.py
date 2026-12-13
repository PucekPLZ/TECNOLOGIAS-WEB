"""Bundle screenshots into a self-contained offline review page."""
import base64
from pathlib import Path
out=Path('evidence')
pages={'visitor':'Storefront','catalog':'Catalog','product':'Product details','cart':'Basket','checkout':'Checkout','contact':'Contact form feedback','buyer-bookings':'Appointment confirmation',
       'prescriptions':'Prescription details','buyer-order':'Order tracking','dashboard':'Administrator dashboard',
       'calendar':'Booking calendar','inventory':'Inventory','products':'Product management','orders':'Order history','about':'About us','brands':'Brands','locations':'Stores','login':'Sign in','register':'Registration','forgot-password':'Account help'}
html="""<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Optica · Client walkthrough</title>
<style>body{margin:0;background:#f6f7f3;color:#102f3a;font:16px/1.5 system-ui}header{background:#102f3a;color:white;padding:2rem 5%}
h1,p{margin:0 0 .6rem}main{margin:2rem 5%}nav{display:flex;flex-wrap:wrap;gap:12px}a{color:#145344}section{margin:3rem 0}
img{display:block;max-width:100%;margin:1rem auto;border:1px solid #d5dedb}summary{cursor:pointer;padding:12px;background:white}details{margin:.5rem 0}
</style><header><h1>Optica · Client walkthrough</h1><p>Student demonstration with sample records and simulated payment.</p>
<p>Choose a screen and expand a device size to compare the layouts. These captures are read-only.</p></header><main><nav>"""
for key,title in pages.items():
    html+=f'<a href="#{key}">{title}</a>'
html+='</nav>'
for key,title in pages.items():
    html+=f'<section id="{key}"><h2>{title}</h2>'
    for width,device in [(1440,'Desktop'),(768,'Tablet'),(390,'Phone')]:
        path=out/f'{key}-{width}.png'
        if not path.exists(): continue
        data=base64.b64encode(path.read_bytes()).decode()
        expanded='open' if width==1440 else ''
        html+=f'<details {expanded}><summary>{device} · {width} px</summary><img alt="{title} on {device}" src="data:image/png;base64,{data}"></details>'
    html+='<a href="#">Back to top</a></section>'
(out/'index.html').write_text(html+'</main></html>')
