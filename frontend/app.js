import {createApp} from '/vendor/vue-3.5.39.js'

const samples = [
  {label: 'Sepet hatırlatması', text: "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder. Samimi ama kısa olsun."},
  {label: 'Şehre özel', text: "Ankara'daki kullanıcılara yeni sezon mesajı gönder."},
  {label: 'Yeni sezon', text: 'Tüm kullanıcılara yeni sezon mesajı gönder.'}
]
const channels = [{id:'sms', label:'SMS'}, {id:'email', label:'E-posta'}]
/** Count Unicode code points in the message template. */
const length = value => [...value].length
/** Format a quantity using Turkish locale conventions. */
const number = value => Number(value || 0).toLocaleString('tr-TR')
/** Return a rounded percentage, using zero for an empty audience. */
const percent = (n, d) => d ? Math.round(100 * n / d) : 0
/** Render a sample recipient's name in the preview template. */
const personalize = text => text.replaceAll('{{first_name}}','Deniz').replaceAll('{{last_name}}','Kaya')

/**
 * Fetch an API resource or submit a JSON body and surface a server error to the caller.
 * @param {string} path API endpoint.
 * @param {object} [body] JSON payload for a POST request.
 * @returns {Promise<Response>} The successful response, including a readable stream when applicable.
 */
async function request(path, body) {
  const response = await fetch(path, body === undefined ? {} : {
    method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body)
  })
  if (!response.ok) {
    const problem = await response.json().catch(() => ({}))
    throw new Error(problem.error || 'Sunucuya ulaşılamadı.')
  }
  return response
}

/**
 * Decode the draft event stream and dispatch each complete JSON event as it arrives.
 * @param {Response} response Draft generation response.
 * @param {(event: string, data: object) => void} onEvent Handler for decoded events.
 */
async function consumeEvents(response, onEvent) {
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
        if (data) onEvent(event,JSON.parse(data))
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
const jobColumns = {
  first_name:'Ad', last_name:'Soyad', channel:'Kanal', attempts:'Deneme sayısı',
  id:'Gönderim kimliği', campaign_id:'Kampanya kimliği', user_id:'Kullanıcı kimliği',
  ...userFields, created_at:'Kullanıcının oluşturulma zamanı', subject:'Konu',
  message:'Mesaj', available_at:'İşleme alınma zamanı'
}

const RecordTable = {
  template:'#record-table',
  props:['title', 'path', 'columns', 'revision'],
  /** Keep pagination and request state independent for each displayed table. */
  data() {
    return {page:1, rows:[], hasMore:false, loading:false, error:'', refreshPending:false}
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
    async load(page) {
      this.loading = true
      this.error = ''
      try {
        const result = await (await request(this.path + '?page=' + page)).json()
        this.rows = result.rows
        this.hasMore = result.hasMore
        this.page = page
      } catch (error) {
        this.error = error.message
      } finally {
        this.loading = false
        if (this.refreshPending) {
          this.refreshPending = false
          this.load(this.page)
        }
      }
    }
  }
}

createApp({
  components:{RecordTable},
  /** Initialize the studio and dashboard state, restoring any editable draft saved in this tab. */
  data() {
    let saved = {}
    try { saved = JSON.parse(sessionStorage.getItem('insider-draft')) || {} } catch {}
    return {
      tables, jobColumns, samples, channels, view:'studio', brief:saved.brief || samples[0].text, generatedBrief:saved.generatedBrief || '',
      draft:saved.draft || '', audience:saved.audience || null, segment:saved.segment || null,
      sms:saved.sms || '', email:saved.email || '', subject:saved.subject || '', error:'', status:'',
      current:'', campaigns:[], trackingBrief:'', rows:[], done:false, busy:false, approving:false
    }
  },
  computed: {
    /** Sum delivery jobs across all channels and statuses in the current snapshot. */
    total() { return this.rows.reduce((n,r) => n + Number(r.total),0) },
    /** Check that the draft still matches the brief, has reachable recipients, and is ready for approval. */
    canApprove() {
      return this.draft && this.brief===this.generatedBrief && !this.busy && !this.approving &&
        this.subject.trim() && this.sms.trim() && this.email.trim() && this.audience?.reachable > 0
    },
    /** Collect the draft fields that should survive a page reload in the same tab. */
    savedDraft() {
      const {brief,generatedBrief,draft,audience,segment,sms,email,subject} = this
      return {brief,generatedBrief,draft,audience,segment,sms,email,subject}
    }
  },
  watch: {
    /** Persist an editable draft or remove the stored copy once it is cleared. */
    savedDraft(value) {
      if (value.draft) sessionStorage.setItem('insider-draft',JSON.stringify(value))
      else sessionStorage.removeItem('insider-draft')
    },
    /** Close the live campaign connection when the user leaves the dashboard. */
    view(value) { if (value !== 'dashboard') this.events?.close() }
  },
  methods: {
    length, number, percent, personalize,
    /** Count jobs in a given state, optionally filtering by delivery channel. */
    sum(state,channel) {
      return this.rows.filter(r=>r.status===state && (!channel || r.channel===channel)).reduce((n,r)=>n+Number(r.total),0)
    },
    /** Return to the studio with the sample brief and an empty proposal. */
    newDraft() {
      this.view='studio'; this.brief=samples[0].text; this.error=''; this.resetProposal()
    },
    /** Clear the generated segment, audience, and editable message fields. */
    resetProposal() {
      this.draft=''; this.generatedBrief=''; this.subject=''; this.sms=''; this.email=''; this.audience=null; this.segment=null
    },
    /** Generate a draft from the current brief and apply audience and content events to the editor. */
    async generate() {
      if(this.busy || this.approving) return
      this.resetProposal(); this.busy=true; this.error=''; this.status='Taslak hazırlanıyor.'
      try {
        const response=await request('/api/drafts',{brief:this.brief})
        await consumeEvents(response,(event,data)=>{
          if(event==='audience') { this.audience=data.audience; this.segment=data.segment }
          if(event==='content' && data.field==='subject') this.subject+=data.text
          if(event==='content' && data.field==='message') { this.sms+=data.text; this.email+=data.text }
          if(event==='ready') { this.generatedBrief=this.brief; this.draft=data.draft }
          if(event==='failure') throw new Error(data.error)
        })
        if(!this.draft) throw new Error('Taslak akışı kesildi. Yeniden oluşturun.')
        this.status='Taslak onaya hazır.'
      } catch(e) { this.error=e.message; this.status='' } finally { this.busy=false }
    },
    /** Submit the edited channel content for approval and remember the approved campaign for the dashboard. */
    async approve() {
      if(!this.canApprove) return
      this.approving=true; this.error=''
      try {
        const result=await (await request('/api/drafts/'+this.draft+'/approve',{subject:this.subject,sms:this.sms,email:this.email})).json()
        this.resetProposal()
        this.current = Number(result.campaign)
        this.status = 'Kampanya onaylandı. Gönderimleri Gönderimler sekmesinden takip edebilirsin.'
      } catch(e) { this.error=e.message } finally { this.approving=false }
    },
    /** Load approved campaigns and start tracking the selected or most recent campaign. */
    async openDashboard() {
      this.view='dashboard'; this.error=''
      try {
        const {campaigns}=await (await request('/api/campaigns')).json()
        if (this.view !== 'dashboard') return
        this.campaigns=campaigns
        this.current=Number(this.current) || Number(campaigns[0]?.id) || ''
        if(this.current) this.watchCampaign()
      } catch(e) { this.error=e.message }
    },
    /** Subscribe to delivery snapshots for the selected campaign until all jobs finish. */
    watchCampaign() {
      this.events?.close(); this.rows=[]; this.done=false; this.error=''
      this.trackingBrief=this.campaigns.find(c=>Number(c.id)===this.current)?.brief || ''
      const events=new EventSource('/api/campaigns/'+this.current+'/events')
      this.events=events
      events.addEventListener('progress',e=>{
        const snapshot=JSON.parse(e.data)
        this.rows=snapshot.channels; this.done=snapshot.done; this.trackingBrief=snapshot.brief; this.error=''
        if(this.done) { this.status='Gönderim tamamlandı.'; events.close() }
      })
      events.onerror=()=>{if(events.readyState!==EventSource.CLOSED) this.status='Canlı bağlantı yenileniyor.'}
    }
  },
  /** Close the live event stream before Vue removes the studio component. */
  beforeUnmount(){ this.events?.close() }
}).mount('#app')
