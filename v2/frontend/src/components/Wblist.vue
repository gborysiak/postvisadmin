<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'

type Row = { rid: number; sid: number; wb: 'W' | 'B'; sender: string; recipient: string }

const props = defineProps<{ username: string; role: 'global' | 'domain' | 'user' }>()

const PAGE = 50
const wb = ref<'B' | 'W'>('B')
const rows = ref<Row[]>([])
const offset = ref(0)
const loading = ref(false)
const error = ref('')
const filter = ref('')

// Un utilisateur ne gère que sa propre adresse ; les admins saisissent le destinataire.
const recipient = ref(props.role === 'user' ? props.username : '')
const sender = ref('')

const messages: Record<string, string> = {
  forbidden: "Vous n'avez pas le droit d'agir sur ce destinataire.",
  unknown_recipient: "Destinataire inconnu d'Amavis (il doit avoir reçu au moins un message).",
  invalid_input: 'Adresse invalide.',
  unauthenticated: 'Session expirée, reconnectez-vous.',
}

async function api(url: string, init?: RequestInit) {
  const r = await fetch(url, { ...init, headers: { 'Content-Type': 'application/json' } })
  const data = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error(messages[data.error] ?? 'Erreur serveur')
  return data
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    rows.value = await api(`/api/wblist?wb=${wb.value}&limit=${PAGE}&offset=${offset.value}`)
  } catch (e) {
    error.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

async function add() {
  error.value = ''
  try {
    await api('/api/wblist', {
      method: 'POST',
      body: JSON.stringify({ recipient: recipient.value, sender: sender.value, wb: wb.value }),
    })
    sender.value = ''
    await load()
  } catch (e) {
    error.value = (e as Error).message
  }
}

async function remove(r: Row) {
  if (!confirm(`Supprimer ${r.sender} pour ${r.recipient} ?`)) return
  error.value = ''
  try {
    await api(`/api/wblist/${r.rid}/${r.sid}`, { method: 'DELETE' })
    await load()
  } catch (e) {
    error.value = (e as Error).message
  }
}

// Filtre côté client sur la page affichée (le serveur pagine).
const shown = computed(() => {
  const f = filter.value.trim().toLowerCase()
  return f ? rows.value.filter((r) => r.sender.includes(f) || r.recipient.includes(f)) : rows.value
})

watch(wb, () => { offset.value = 0; load() })
onMounted(load)
</script>

<template>
  <section>
    <nav class="tabs">
      <button :class="{ on: wb === 'B' }" @click="wb = 'B'">Liste noire</button>
      <button :class="{ on: wb === 'W' }" @click="wb = 'W'">Liste blanche</button>
    </nav>

    <form class="add" @submit.prevent="add">
      <input v-model="recipient" :readonly="props.role === 'user'" placeholder="Destinataire" title="Adresse du destinataire (@. = liste globale, super-admin)" required />
      <input v-model="sender" placeholder="Expéditeur" title="Adresse ou @domaine à bloquer/autoriser" required />
      <button>Ajouter</button>
    </form>

    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <input v-model="filter" class="filter" placeholder="Filtrer la page…" />

    <table>
      <thead><tr><th>Destinataire</th><th>Expéditeur</th><th></th></tr></thead>
      <tbody>
        <tr v-for="r in shown" :key="`${r.rid}-${r.sid}`">
          <td>{{ r.recipient }}</td>
          <td>{{ r.sender }}</td>
          <td><button class="del" @click="remove(r)">Supprimer</button></td>
        </tr>
        <tr v-if="!shown.length"><td colspan="3" class="empty">{{ loading ? 'Chargement…' : 'Aucune entrée' }}</td></tr>
      </tbody>
    </table>

    <div class="pager">
      <button :disabled="offset === 0" @click="offset -= PAGE; load()">Précédent</button>
      <button :disabled="rows.length < PAGE" @click="offset += PAGE; load()">Suivant</button>
    </div>
  </section>
</template>

<style scoped>
.tabs { display: flex; gap: .4rem; margin-bottom: 1rem; }
.tabs .on { background: #2f5fd0; color: #fff; }
.add { display: grid; grid-template-columns: 1fr 1fr auto; gap: .5rem; margin-bottom: .8rem; }
.filter { width: 100%; box-sizing: border-box; margin-bottom: .6rem; }
input, button { padding: .5rem; font-size: .95rem; }
.add input { min-width: 0; }
table { width: 100%; border-collapse: collapse; }
th, td { text-align: left; padding: .45rem .5rem; border-bottom: 1px solid #ddd; }
.empty { text-align: center; color: #777; }
.del { color: #b00020; }
.err { color: #b00020; }
.pager { display: flex; gap: .5rem; justify-content: flex-end; margin-top: .8rem; }
</style>
