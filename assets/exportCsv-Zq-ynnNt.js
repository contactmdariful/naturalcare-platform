function u(a,t,l){if(!t.length)return;const c=l??Object.keys(t[0]).map(e=>({key:e,label:e})),r=c.map(e=>`"${e.label}"`).join(","),s=t.map(e=>c.map(i=>{const m=e[i.key]??"";return`"${String(m).replace(/"/g,'""')}"`}).join(",")).join(`
`),b="\uFEFF",p=new Blob([b+r+`
`+s],{type:"text/csv;charset=utf-8;"}),o=URL.createObjectURL(p),n=document.createElement("a");n.href=o,n.download=`${a}.csv`,n.click(),URL.revokeObjectURL(o)}export{u as e};
