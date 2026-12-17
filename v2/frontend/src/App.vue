<script setup lang="ts">
import { ref } from 'vue'
import Wblist from './components/Wblist.vue'

type Me = { username: string; role: 'global' | 'domain' | 'user'; domains: string[] }
const roleLabel = { global: 'super-admin', domain: 'admin de domaine', user: 'utilisateur' }

const username = ref('')
const password = ref('')
const error = ref('')
const me = ref<Me | null>(null)

async function login() {
  error.value = ''
  const r = await fetch('/api/login', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ username: username.value, password: password.value }),
  })
  if (r.ok) me.value = await r.json()
  else error.value = 'Identifiant ou mot de passe invalide'
  password.value = ''
}

async function logout() {
  await fetch('/api/logout', { method: 'POST' })
  me.value = null
}
</script>

<template>
  <main class="box">
    <h1>PostVis Admin</h1>
    <template v-if="!me">
      <form @submit.prevent="login">
        <input v-model="username" placeholder="Adresse e-mail" autocomplete="username" required />
        <input v-model="password" type="password" placeholder="Mot de passe" autocomplete="current-password" required />
        <button>Se connecter</button>
        <p v-if="error" class="err">{{ error }}</p>
      </form>
    </template>
    <template v-else>
      <p>Connecté : <b>{{ me.username }}</b> ({{ roleLabel[me.role] }}) — {{ me.domains.join(', ') }}</p>
      <button @click="logout">Se déconnecter</button>
      <Wblist :username="me.username" :role="me.role" />
    </template>
  </main>
</template>

<style scoped>
.box { max-width: 760px; margin: 6vh auto; padding: 0 1rem; font-family: system-ui, sans-serif; }
form:not(.add) { max-width: 360px; }
form { display: grid; gap: .6rem; }
input, button { padding: .6rem; font-size: 1rem; }
.err { color: #b00020; }
</style>
