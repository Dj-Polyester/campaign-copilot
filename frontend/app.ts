import {createApp, defineComponent, type PropType} from 'vue'
import type {Campaign, Channel, CopyField, Count, DraftEvent, Page, Progress, Ready, SavedDraft, View} from './types'

const samples = [
  {label: 'Sepet hatırlatması', text: "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder. Samimi ama kısa olsun."},
  {label: 'Şehre özel', text: "Ankara'daki kullanıcılara yeni sezon mesajı gönder."},
  {label: 'Yeni sezon', text: 'Tüm kullanıcılara yeni sezon mesajı gönder.'}
]
const channels = [{id:'sms', label:'SMS'}, {id:'email', label:'E-posta'}] as const
/** Count Unicode code points in the message template. */
const length = (value: string) => [...value].length
/** Format a quantity using Turkish locale conventions. */
const number = (value: number) => Number(value || 0).toLocaleString('tr-TR')
/** Return a rounded percentage, using zero for an empty audience. */
const percent = (n: number, d: number) => d ? Math.round(100 * n / d) : 0
/** Render a sample recipient's name in the preview template. */
const personalize = (text: string) => text.replaceAll('{{first_name}}','Deniz').replaceAll('{{last_name}}','Kaya')

/** Format only public error codes for display, including failures before a server reply. */
function errorText(error: unknown) {
  return 'Bir hata meydana geldi. Hata kodu: ' + (error instanceof ApiError ? error.message : 'UI-001')
}

/** Carry a public server reference through both JSON and streaming request paths. */
class ApiError extends Error {}

/**
 * Fetch an API resource or submit a JSON body and surface a server error to the caller.
 * @param path API endpoint.
 * @param body JSON payload for a POST request.
 * @returns The successful response, including a readable stream when applicable.
 */
async function request(path: string, body?: object): Promise<Response> {
  const response = await fetch(path, body === undefined ? {} : {
    method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body)
  })
  if (!response.ok) {
    const problem = await response.json().catch(() => ({}))
    throw new ApiError(problem.code || 'HTTP-' + response.status)
  }
  return response
}

/**
 * Decode the draft event stream and dispatch each complete JSON event as it arrives.
 * @param response Draft generation response.
 * @param onEvent Handler for each named event and its corresponding payload.
 */
async function consumeEvents(response: Response, onEvent: (message: DraftEvent) => void | Promise<void>) {
  if (!response.body) throw new Error('Empty draft stream')
  const reader = response.body.pipeThrough(new TextDecoderStream()).getReader()
  let buffer = ''
  try {
    while (true) {
      const {value,done} = await reader.read()
      if (done) break
      buffer += value
      let end
      while ((end = buffer.indexOf('\n\n')) !== -1) {
        const lines = buffer.slice(0,end).split('\n')
        buffer = buffer.slice(end+2)
        const event = lines.find(line => line.startsWith('event: '))?.slice(7)
        const data = lines.find(line => line.startsWith('data: '))?.slice(6)
        if (event && data) await onEvent({event, data:JSON.parse(data)} as DraftEvent)
      }
    }
  } finally {
    reader.releaseLock()
  }
}

// Keep database values intact and localize only the visible table and column headings.
const userFields = {
  first_name:'Ad', last_name:'Soyad', email:'E-posta', phone:'Telefon', city:'Şehir',
  sms_consent:'Sms izni', email_consent:'E-posta izni', created_at:'Oluşturulma zamanı'
}
const tables = [
  {title:'Kullanıcılar', path:'/api/tables/users', columns:{id:'Kullanıcı kimliği', ...userFields}},
  {title:'Ürünler', path:'/api/tables/products', columns:{
    id:'Ürün kimliği', product_name:'Ürün adı', product_type:'Ürün türü'
  }},
  {title:'Kullanıcı olayları', path:'/api/tables/user_events', columns:{
    id:'Olay kimliği', transaction_id:'İşlem kimliği', user_id:'Kullanıcı kimliği',
    product_id:'Ürün kimliği', event_type:'Olay türü', occurred_at:'Gerçekleşme zamanı'
  }},
  {title:'Kampanyalar', path:'/api/tables/campaigns', columns:{
    id:'Kampanya kimliği', brief:'Kampanya açıklaması', segment_rule:'Kitle kuralı', created_at:'Oluşturulma zamanı'
  }}
]
const recipientColumns = {
  id:'Kullanıcı kimliği', first_name:'Ad', last_name:'Soyad', phone:'Telefon', email:'E-posta',
  sms_consent:'Sms izni', email_consent:'E-posta izni'
}
const jobColumns = {
  channel:'Kanal', attempts:'Deneme sayısı',
  id:'Gönderim kimliği', campaign_id:'Kampanya kimliği', user_id:'Kullanıcı kimliği',
  ...userFields, created_at:'Kullanıcının oluşturulma zamanı', subject:'Konu',
  message:'Mesaj', available_at:'İşleme alınma zamanı'
}

const RecordTable = defineComponent({
  template:'#record-table',
  props:{title:String, path:String, columns:Object as PropType<Record<string,string>>, revision:Array as PropType<Count[]>},
  /** Keep pagination and request state independent for each displayed table. */
  data() {
    return {page:1, rows:[] as Page['rows'], hasMore:false, loading:false, error:'', refreshPending:false}
  },
  /** Load the first page when this table is opened. */
  mounted() { if (this.path) this.load(1) },
  watch:{
    /** Refresh the visible delivery rows when a new progress snapshot arrives. */
    revision() {
      if (this.loading) this.refreshPending = true
      else this.load(this.page)
    }
  },
  methods:{
    /** Load a page and apply any live update received during the request. */
    async load(page: number) {
      if (!this.path) return
      this.loading = true
      this.error = ''
      try {
        const result: Page = await (await request(this.path + '?page=' + page)).json()
        this.rows = result.rows
        this.hasMore = result.hasMore
        this.page = page
      } catch (error) {
        this.error = errorText(error)
      } finally {
        this.loading = false
        if (this.refreshPending) {
          this.refreshPending = false
          this.load(this.page)
        }
      }
    }
  }
})

const Studio = defineComponent({
  components:{RecordTable},
  /** Initialize the studio and dashboard state, restoring any editable draft saved in this tab. */
  data() {
    let saved: Partial<SavedDraft> & {sms?: string; email?: string} = {}
    try { saved = JSON.parse(sessionStorage.getItem('insider-draft') ?? 'null') || {} } catch {}
    return {
      tables, jobColumns, recipientColumns, samples, channels, view:'studio' as View, brief:saved.brief || samples[0].text, generatedBrief:saved.generatedBrief || '',
      draft:saved.draft || '', audience:saved.audience || null, segment:saved.segment || null,
      message:saved.message ?? saved.sms ?? saved.email ?? '', subject:saved.subject || '', error:'', status:'',
      current:'' as number | '', campaigns:[] as Campaign[], events:null as EventSource | null, trackingBrief:'', rows:[] as Count[], done:false, busy:false, approving:false
    }
  },
  computed: {
    /** Sum delivery jobs across all channels and statuses in the current snapshot. */
    total(): number { return this.rows.reduce((n,r) => n + Number(r.total),0) },
    /** Check that the draft still matches the brief, has reachable recipients, and is ready for approval. */
    canApprove(): boolean {
      return !!this.draft && this.brief===this.generatedBrief && !this.busy && !this.approving &&
        !!this.subject.trim() && !!this.message.trim() && (this.audience?.reachable ?? 0) > 0
    },
    /** Collect the draft fields that should survive a page reload in the same tab. */
    savedDraft(): SavedDraft {
      const {brief,generatedBrief,draft,audience,segment,message,subject} = this
      return {brief,generatedBrief,draft,audience,segment,message,subject}
    }
  },
  watch: {
    /** Persist an editable draft or remove the stored copy once it is cleared. */
    savedDraft(value: SavedDraft) {
      if (value.draft) sessionStorage.setItem('insider-draft',JSON.stringify(value))
      else sessionStorage.removeItem('insider-draft')
    },
    /** Close the live campaign connection when the user leaves the dashboard. */
    view(value: View) { if (value !== 'dashboard') this.events?.close() }
  },
  methods: {
    length, number, percent, personalize,
    /** Clip excess inserted characters while preserving the suffix and counting Unicode code points. */
    editCopy(event: Event, limit: number) {
      const input = event.target
      if (!(input instanceof HTMLInputElement || input instanceof HTMLTextAreaElement)) return
      if (input.id !== 'subject' && input.id !== 'message') return
      const excess = length(input.value) - limit
      if (excess > 0) {
        const prefix = [...input.value.slice(0, (input.selectionStart ?? input.value.length))]
        const start = prefix.slice(0, Math.max(0, prefix.length - excess)).join('').length
        input.setRangeText('', start, (input.selectionStart ?? input.value.length), 'end')
      }
      this[input.id] = input.value
    },
    /** Count jobs in a given state, optionally filtering by delivery channel. */
    sum(state: string, channel?: Channel) {
      return this.rows.filter(r=>r.status===state && (!channel || r.channel===channel)).reduce((n,r)=>n+Number(r.total),0)
    },
    /** Return to the studio with the sample brief and an empty proposal. */
    newDraft() {
      this.view='studio'; this.brief=samples[0].text; this.error=''; this.resetProposal()
    },
    /** Clear the generated segment, audience, and editable message fields. */
    resetProposal() {
      this.draft=''; this.generatedBrief=''; this.subject=''; this.message=''; this.audience=null; this.segment=null
    },
    /** Generate a draft from the current brief and apply audience and content events to the editor. */
    async generate() {
      if(this.busy || this.approving) return
      this.resetProposal(); this.busy=true; this.error=''; this.status='Taslak hazırlanıyor.'
      const received = {subject:'', message:''}
      let activeField: CopyField | undefined, ready: Ready | undefined, timer: number | undefined
      let finish!: () => void
      const displayed = new Promise<void>(resolve => { finish = resolve })
      /** Read one whole word; the last word may still be split across incoming events. */
      const nextWord = (field: CopyField, shown: string) => {
        const rest = received[field].slice(shown.length)
        const complete = ready || field !== activeField
        return rest.match(complete ? /^\s*\S+\s*|^\s+$/u : /^\s*\S+\s+/u)?.[0] || ''
      }
      /** Reveal the complete subject before displaying any words from the shared body. */
      const paint = () => {
        const subjectWord = nextWord('subject', this.subject)
        if (subjectWord) this.subject += subjectWord
        else if (ready || (received.subject && activeField === 'message')) {
          this.message += nextWord('message', this.message)
        }
        if (ready && this.subject === received.subject && this.message === received.message) finish()
        else if (!timer) timer = window.setInterval(paint,140)
      }
      try {
        const response=await request('/api/drafts',{brief:this.brief})
        await consumeEvents(response,({event,data})=>{
          if(event==='retry') {
            // Discard the previous attempt's visible copy and buffered words before replay.
            clearInterval(timer)
            timer = activeField = undefined
            received.subject = received.message = ''
            this.resetProposal()
            this.status = `Taslak düzeltiliyor (${data.attempt}/${data.maxAttempts}).`
          }
          if(event==='audience') { this.audience=data.audience; this.segment=data.segment }
          if(event==='content' && Object.hasOwn(received,data.field)) {
            activeField = data.field
            received[activeField] += data.text
            if (!timer) paint()
          }
          if(event==='ready') {
            for (const field of ['subject','message'] as const) {
              if (!data[field].startsWith(received[field])) throw new Error('Taslak metni akışla eşleşmedi. Yeniden oluşturun.')
              received[field] = data[field]
            }
            ready = data
            if (!timer) paint()
          }
          if(event==='failure') throw new ApiError(data.code)
        })
        if(!ready) throw new Error('Taslak akışı kesildi. Yeniden oluşturun.')
        await displayed
        this.generatedBrief=this.brief; this.draft=ready.draft
        this.status='Taslak onaya hazır.'
      } catch(e) { this.resetProposal(); this.error=errorText(e); this.status='' } finally { clearInterval(timer); this.busy=false }
    },
    /** Submit the edited channel content for approval and open live tracking for the approved campaign. */
    async approve() {
      if(!this.canApprove) return
      this.approving=true; this.error=''
      try {
        const result: {campaign: number}=await (await request('/api/drafts/'+this.draft+'/approve',{subject:this.subject,sms:this.message,email:this.message})).json()
        this.resetProposal()
        this.current = Number(result.campaign)
        this.status = 'Kampanya onaylandı.'
        await this.openDashboard()
      } catch(e) { this.error=errorText(e) } finally { this.approving=false }
    },
    /** Load approved campaigns and start tracking the selected or most recent campaign. */
    async openDashboard() {
      this.view='dashboard'; this.error=''
      try {
        const {campaigns}: {campaigns: Campaign[]}=await (await request('/api/campaigns')).json()
        if (this.view !== 'dashboard') return
        this.campaigns=campaigns
        this.current=Number(this.current) || Number(campaigns[0]?.id) || ''
        if(this.current) this.watchCampaign()
      } catch(e) { this.error=errorText(e) }
    },
    /** Subscribe to delivery snapshots for the selected campaign until all jobs finish. */
    watchCampaign() {
      this.events?.close(); this.rows=[]; this.done=false; this.error=''
      this.trackingBrief=this.campaigns.find(c=>Number(c.id)===this.current)?.brief || ''
      const events=new EventSource('/api/campaigns/'+this.current+'/events')
      this.events=events
      events.addEventListener('progress',e=>{
        const snapshot: Progress=JSON.parse(e.data)
        this.rows=snapshot.channels; this.done=snapshot.done; this.trackingBrief=snapshot.brief; this.error=''
        if(this.done) { this.status='Gönderim tamamlandı.'; events.close() }
      })
      events.addEventListener('failure', e => {
        this.error = errorText(new ApiError(JSON.parse(e.data).code))
        events.close()
      })
      events.onerror=()=>{if(events.readyState!==EventSource.CLOSED) this.status='Canlı bağlantı yenileniyor.'}
    }
  },
  /** Close the live event stream before Vue removes the studio component. */
  beforeUnmount(){ this.events?.close() }
})

createApp(Studio).mount('#app')
