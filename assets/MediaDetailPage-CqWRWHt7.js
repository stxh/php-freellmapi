import{Er as e,Xn as t,fr as n,hr as r,pr as i,yr as a}from"./vendor-CDmryTZ2.js";import{r as o}from"./i18n-DweYKc6k.js";import{d as s,f as c,p as l,r as u,y as d}from"./index-DgFAqygr.js";import{t as f}from"./page-header-C8-ny3IM.js";import{t as p}from"./models-tabs-Bs5hCE8A.js";import{r as m}from"./markdown-0_Rcjuht.js";var h=m();function g({modality:m}){let{t:g}=o(),{id:_}=e(),v=_?decodeURIComponent(_):``,y=r(),{data:b,isLoading:x}=i({queryKey:[`media`],queryFn:()=>d(`/api/media`)}),{data:S}=i({queryKey:[`unified-key`],queryFn:()=>d(`/api/settings/api-key`)}),C=n({mutationFn:e=>d(`/api/media/${e.mediaId}`,{method:`PUT`,body:JSON.stringify({enabled:e.enabled})}),onSuccess:()=>y.invalidateQueries({queryKey:[`media`]})}),w=(b?.models??[]).filter(e=>e.modality===m&&e.displayName===v),T=w.map(e=>e.quotaLabel).find(Boolean),E=w[0]?.modelId??`auto`,D=c(),O=S?.apiKey||`YOUR_API_KEY`,k=m===`image`?`curl ${D}/images/generations \\
  -H "Authorization: Bearer ${O}" \\
  -H "Content-Type: application/json" \\
  -d '{
    "model": "${E}",
    "prompt": "a red cat"
  }'`:m===`video`?`curl ${D}/videos/generations \\
  -H "Authorization: Bearer ${O}" \\
  -H "Content-Type: application/json" \\
  -d '{
    "model": "${E}",
    "prompt": "a sunrise over a quiet lake"
  }' --output video.mp4`:m===`transcription`?`curl ${D}/audio/transcriptions \\
  -H "Authorization: Bearer ${O}" \\
  -F file=@audio.mp3 \\
  -F model="${E}"`:`curl ${D}/audio/speech \\
  -H "Authorization: Bearer ${O}" \\
  -H "Content-Type: application/json" \\
  -d '{
    "model": "${E}",
    "input": "Hello world"
  }' --output speech.mp3`;return(0,h.jsxs)(`div`,{children:[(0,h.jsx)(f,{title:v||g(`models.providersHeading`),description:g(`models.providersHeading`),divider:!1,actions:(0,h.jsx)(p,{})}),(0,h.jsxs)(`div`,{className:`space-y-6`,children:[(0,h.jsxs)(a,{to:m===`transcription`?`/models/audio`:`/models/${m}`,className:`inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground`,children:[(0,h.jsx)(t,{className:`size-4`}),g(`models.backToModels`)]}),x?(0,h.jsx)(`p`,{className:`text-sm text-muted-foreground`,children:g(`common.loading`)}):w.length===0?(0,h.jsx)(`div`,{className:`rounded-3xl border border-dashed p-8 text-center`,children:(0,h.jsx)(`p`,{className:`text-sm text-muted-foreground`,children:g(`models.modelNotFound`)})}):(0,h.jsxs)(h.Fragment,{children:[(0,h.jsxs)(`div`,{className:`flex items-center gap-2 flex-wrap`,children:[(0,h.jsx)(`span`,{className:`text-[11px] rounded-full px-2 py-0.5 bg-muted text-muted-foreground`,children:g(`models.providerCount`,{count:w.length})}),T&&(0,h.jsx)(`span`,{className:`text-[11px] rounded-full px-2 py-0.5 bg-muted text-muted-foreground tabular-nums`,children:T})]}),(0,h.jsxs)(`div`,{className:`rounded-2xl border bg-card p-4`,children:[(0,h.jsx)(`h2`,{className:`text-sm font-medium`,children:g(`models.providerIdsHeading`)}),(0,h.jsx)(`p`,{className:`mt-0.5 mb-3 text-xs text-muted-foreground`,children:g(`models.providerIdsHint`)}),(0,h.jsx)(`div`,{className:`space-y-1.5`,children:w.map(e=>(0,h.jsxs)(`div`,{className:`flex items-center gap-2 text-xs ${e.enabled?``:`opacity-50`}`,children:[(0,h.jsx)(`span`,{className:`w-28 shrink-0 text-muted-foreground`,children:e.platform}),(0,h.jsx)(`code`,{className:`min-w-0 flex-1 truncate font-mono text-[11px]`,children:e.modelId}),e.keyCount===0&&(0,h.jsx)(`span`,{className:`text-[10px] rounded-full px-1.5 py-0.5 bg-amber-600/15 text-amber-700 dark:bg-amber-400/15 dark:text-amber-400`,children:g(`models.noKey`)}),(0,h.jsx)(l,{text:e.modelId,label:g(`models.copyModelName`)}),(0,h.jsx)(u,{checked:e.enabled,onCheckedChange:t=>C.mutate({mediaId:e.id,enabled:t})})]},e.id))})]}),(0,h.jsx)(s,{snippet:k})]})]})]})}export{g as default};