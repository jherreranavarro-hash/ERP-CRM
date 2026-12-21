<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import Encabezado from '@/Components/Encabezado.vue';
import Chip from '@/Components/Chip.vue';
import Kpi from '@/Components/Kpi.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import Interruptor from '@/Components/Interruptor.vue';
import Icono from '@/Components/Icono.vue';
import Vacio from '@/Components/Vacio.vue';
import { pesos } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Montos { ingresos: number; gastos: number; resultado: number }
interface Centro extends Montos { id: number; codigo: string; nombre: string; responsable: string | null; unidad_negocio_id: number; activo: boolean }
interface Unidad extends Montos { id: number; codigo: string; nombre: string; activa: boolean; centros: Centro[] }
const props = defineProps<{ unidades: Unidad[]; sinAsignar: Montos; filtros: { desde: string; hasta: string } }>();
const puede = usePermisos();
const f = reactive({ ...props.filtros });
watch(f, () => router.get('/finanzas/centros-de-costo', { ...f }, { preserveState: true, replace: true }));
const total = computed(() => props.unidades.reduce((s, u) => ({ ingresos: s.ingresos + u.ingresos, gastos: s.gastos + u.gastos }), { ingresos: props.sinAsignar.ingresos, gastos: props.sinAsignar.gastos }));
const activas = computed(() => props.unidades.filter((u) => u.activa));
const opts = { preserveScroll: true, onSuccess: () => { abiertoCentro.value = false; abiertaUnidad.value = false; } };

// Unidad de negocio
const unidadEditando = ref<Unidad | null>(null);
const abiertaUnidad = ref(false);
const formUnidad = useForm({ codigo: '', nombre: '', activa: true });
function abrirUnidad(u: Unidad | null) {
    unidadEditando.value = u;
    formUnidad.clearErrors();
    Object.assign(formUnidad, u ? { codigo: u.codigo, nombre: u.nombre, activa: u.activa } : { codigo: '', nombre: '', activa: true });
    abiertaUnidad.value = true;
}
const guardarUnidad = () => (unidadEditando.value ? formUnidad.put(`/finanzas/unidades-de-negocio/${unidadEditando.value.id}`, opts) : formUnidad.post('/finanzas/unidades-de-negocio', opts));

// Centro de costo
const centroEditando = ref<Centro | null>(null);
const abiertoCentro = ref(false);
const form = useForm({ unidad_negocio_id: null as number | null, codigo: '', nombre: '', responsable: '', activo: true });
const prefijo = computed(() => props.unidades.find((u) => u.id === form.unidad_negocio_id)?.codigo);
function abrirCentro(c: Centro | null, unidad?: Unidad) {
    centroEditando.value = c;
    form.clearErrors();
    Object.assign(form, c
        ? { unidad_negocio_id: c.unidad_negocio_id, codigo: c.codigo, nombre: c.nombre, responsable: c.responsable ?? '', activo: c.activo }
        : { unidad_negocio_id: unidad?.id ?? activas.value[0]?.id ?? null, codigo: unidad ? `${unidad.codigo}-` : '', nombre: '', responsable: '', activo: true });
    abiertoCentro.value = true;
}
const guardarCentro = () => (centroEditando.value ? form.put(`/finanzas/centros-de-costo/${centroEditando.value.id}`, opts) : form.post('/finanzas/centros-de-costo', opts));
</script>

<template>
    <Head title="Unidades y centros de costo" />
    <Encabezado titulo="Unidades y centros de costo" bajada="Cada centro pertenece a una unidad de negocio. El resultado sale de los asientos del período; las líneas sin centro quedan en «Sin asignar».">
        <input v-model="f.desde" type="date" class="campo h-12 w-auto" aria-label="Desde" />
        <input v-model="f.hasta" type="date" class="campo h-12 w-auto" aria-label="Hasta" />
        <a v-if="puede('finanzas.centro-de-costos.exportar')" :href="`/finanzas/centros-de-costo?desde=${f.desde}&hasta=${f.hasta}&exportar=1`" class="btn btn-secundario no-underline"><Icono nombre="descargar" :tamano="18" /> Exportar</a>
        <button v-if="puede('finanzas.centro-de-costos.crear')" class="btn btn-secundario" @click="abrirUnidad(null)"><Icono nombre="mas" :tamano="18" /> Nueva unidad</button>
        <button v-if="puede('finanzas.centro-de-costos.crear') && activas.length" class="btn btn-primario" @click="abrirCentro(null)"><Icono nombre="mas" :tamano="18" /> Nuevo centro</button>
    </Encabezado>

    <div class="mb-6 grid gap-4 sm:grid-cols-3">
        <Kpi etiqueta="Ingresos" :valor="pesos(total.ingresos)" />
        <Kpi etiqueta="Gastos" :valor="pesos(total.gastos)" />
        <Kpi etiqueta="Resultado" :valor="pesos(total.ingresos - total.gastos)" :tono="total.ingresos - total.gastos < 0 ? 'error' : 'ok'" />
    </div>

    <Vacio v-if="!unidades.length" titulo="Aún no hay unidades de negocio" texto="Crea la primera unidad y luego sus centros de costo." />

    <div v-for="u in unidades" :key="u.id" class="tarjeta mb-6 overflow-x-auto">
        <div class="flex flex-wrap items-center justify-between gap-3 px-6 pb-2 pt-5">
            <h2 class="titulo-ancho text-[18px] font-bold">{{ u.nombre }} <span class="num text-grafito">· {{ u.codigo }}</span> <Chip v-if="!u.activa" chico>Inactiva</Chip></h2>
            <div class="flex gap-2">
                <button v-if="puede('finanzas.centro-de-costos.crear') && u.activa" class="btn btn-secundario btn-sm" @click="abrirCentro(null, u)">Agregar centro</button>
                <button v-if="puede('finanzas.centro-de-costos.editar')" class="btn btn-secundario btn-sm" @click="abrirUnidad(u)">Editar unidad</button>
            </div>
        </div>
        <table class="tabla">
            <thead><tr><th>Código</th><th>Centro</th><th>Responsable</th><th class="text-right">Ingresos</th><th class="text-right">Gastos</th><th class="text-right">Resultado</th><th></th></tr></thead>
            <tbody>
                <tr v-for="c in u.centros" :key="c.id">
                    <td class="num font-semibold">{{ c.codigo }}</td>
                    <td>{{ c.nombre }} <Chip v-if="!c.activo" chico>Inactivo</Chip></td>
                    <td>{{ c.responsable ?? '—' }}</td>
                    <td class="num text-right">{{ pesos(c.ingresos) }}</td>
                    <td class="num text-right">{{ pesos(c.gastos) }}</td>
                    <td class="num text-right font-semibold" :class="c.resultado < 0 ? 'text-estado-error' : ''">{{ pesos(c.resultado) }}</td>
                    <td class="text-right"><button v-if="puede('finanzas.centro-de-costos.editar')" class="btn btn-secundario btn-sm" @click="abrirCentro(c)">Editar</button></td>
                </tr>
                <tr v-if="!u.centros.length"><td colspan="7" class="text-grafito">Sin centros de costo.</td></tr>
                <tr class="font-semibold">
                    <td></td><td>Total {{ u.nombre }}</td><td></td>
                    <td class="num text-right">{{ pesos(u.ingresos) }}</td>
                    <td class="num text-right">{{ pesos(u.gastos) }}</td>
                    <td class="num text-right" :class="u.resultado < 0 ? 'text-estado-error' : ''">{{ pesos(u.resultado) }}</td><td></td>
                </tr>
            </tbody>
        </table>
    </div>

    <div v-if="sinAsignar.ingresos || sinAsignar.gastos" class="tarjeta p-6 text-grafito">
        Sin asignar: ingresos {{ pesos(sinAsignar.ingresos) }} · gastos {{ pesos(sinAsignar.gastos) }}
    </div>

    <Modal :abierto="abiertaUnidad" :titulo="unidadEditando ? 'Editar unidad de negocio' : 'Nueva unidad de negocio'" @cerrar="abiertaUnidad = false">
        <div class="grid gap-4 sm:grid-cols-2">
            <Campo etiqueta="Código (prefijo de sus centros)" id="un-codigo" obligatorio :error="formUnidad.errors.codigo"><input id="un-codigo" v-model="formUnidad.codigo" class="campo h-11 uppercase" maxlength="10" :disabled="!!unidadEditando" /></Campo>
            <Campo etiqueta="Nombre" id="un-nombre" obligatorio :error="formUnidad.errors.nombre"><input id="un-nombre" v-model="formUnidad.nombre" class="campo h-11" maxlength="100" /></Campo>
        </div>
        <div class="mt-4"><Interruptor v-model="formUnidad.activa" etiqueta="Activa" /></div>
        <p v-if="formUnidad.errors.activa" class="mt-2 text-estado-error">{{ formUnidad.errors.activa }}</p>
        <template #pie>
            <button class="btn btn-secundario" @click="abiertaUnidad = false">Cancelar</button>
            <button class="btn btn-primario" :disabled="formUnidad.processing" @click="guardarUnidad">Guardar</button>
        </template>
    </Modal>

    <Modal :abierto="abiertoCentro" :titulo="centroEditando ? 'Editar centro de costo' : 'Nuevo centro de costo'" @cerrar="abiertoCentro = false">
        <div class="grid gap-4 sm:grid-cols-2">
            <Campo etiqueta="Unidad de negocio" id="cc-unidad" obligatorio :error="form.errors.unidad_negocio_id" class="sm:col-span-2">
                <select id="cc-unidad" v-model="form.unidad_negocio_id" class="campo h-11"><option v-for="u in activas" :key="u.id" :value="u.id">{{ u.nombre }} ({{ u.codigo }})</option></select>
            </Campo>
            <Campo :etiqueta="prefijo ? `Código (empieza con ${prefijo}-)` : 'Código'" id="cc-codigo" obligatorio :error="form.errors.codigo"><input id="cc-codigo" v-model="form.codigo" class="campo h-11 uppercase" maxlength="20" /></Campo>
            <Campo etiqueta="Nombre" id="cc-nombre" obligatorio :error="form.errors.nombre"><input id="cc-nombre" v-model="form.nombre" class="campo h-11" maxlength="100" /></Campo>
            <Campo etiqueta="Responsable" id="cc-resp" :error="form.errors.responsable" class="sm:col-span-2"><input id="cc-resp" v-model="form.responsable" class="campo h-11" maxlength="100" /></Campo>
        </div>
        <div class="mt-4"><Interruptor v-model="form.activo" etiqueta="Activo" /></div>
        <template #pie>
            <button class="btn btn-secundario" @click="abiertoCentro = false">Cancelar</button>
            <button class="btn btn-primario" :disabled="form.processing" @click="guardarCentro">Guardar</button>
        </template>
    </Modal>
</template>
