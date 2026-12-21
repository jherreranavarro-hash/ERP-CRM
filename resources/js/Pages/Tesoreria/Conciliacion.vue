<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import type { Paginado } from '@/types';
import Encabezado from '@/Components/Encabezado.vue';
import Kpi from '@/Components/Kpi.vue';
import Paginacion from '@/Components/Paginacion.vue';
import Vacio from '@/Components/Vacio.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import Icono from '@/Components/Icono.vue';
import { fecha, pesos } from '@/lib/formato';
import { usePermisos } from '@/lib/permisos';

interface Candidata { id: number; asiento: number; asiento_id: number; fecha: string; glosa: string }
interface Movimiento { id: number; fecha: string; descripcion: string; referencia: string | null; monto: number; saldo: number | null; asiento: { id: number; numero: number; glosa: string } | null; candidatas: Candidata[] }
const props = defineProps<{
    cuentas: { id: number; nombre: string }[];
    cuenta: number | null;
    vista: string;
    movimientos: Paginado<Movimiento> | null;
    resumen: { saldo_libro: number; saldo_banco: number | null; pendientes: number; conciliados: number } | null;
    contrapartidas: { id: number; codigo: string; nombre: string; tipo: string; exige_centro_costo: boolean }[];
    centros: { id: number; codigo: string; nombre: string }[];
}>();
const puede = usePermisos();
const page = usePage();
const errores = computed(() => Object.values(page.props.errors ?? {}) as string[]);

const cuenta = ref(props.cuenta);
const vista = ref(props.vista);
watch([cuenta, vista], () => router.get('/tesoreria/conciliacion', { cuenta: cuenta.value, vista: vista.value }, { preserveState: true, replace: true }));
const vistas: Record<string, string> = { pendiente: 'Por conciliar', conciliado: 'Conciliados', ignorado: 'Ignorados' };

const cargando = ref(false);
const carga = useForm<{ cuenta_bancaria_id: number | null; archivo: File | null }>({ cuenta_bancaria_id: props.cuenta, archivo: null });
const importar = () => { carga.cuenta_bancaria_id = cuenta.value; carga.post('/tesoreria/conciliacion/importar', { forceFormData: true, preserveScroll: true, onSuccess: () => { cargando.value = false; carga.reset('archivo'); } }); };
const automatica = () => router.post('/tesoreria/conciliacion/automatica', { cuenta_bancaria_id: cuenta.value }, { preserveScroll: true });

const post = (m: Movimiento, accion: string, datos: Record<string, number> = {}) => router.post(`/tesoreria/movimientos/${m.id}/${accion}`, datos, { preserveScroll: true });

const registrando = ref<Movimiento | null>(null);
const form = useForm({ cuenta_id: null as number | null, centro_costo_id: null as number | null, glosa: '' });
const exigeCentro = computed(() => props.contrapartidas.find((c) => c.id === form.cuenta_id)?.exige_centro_costo ?? false);
const abrirRegistro = (m: Movimiento) => { form.reset(); form.clearErrors(); form.glosa = m.descripcion; registrando.value = m; };
const registrar = () => form.post(`/tesoreria/movimientos/${registrando.value!.id}/registrar`, { preserveScroll: true, onSuccess: () => (registrando.value = null) });
const diferencia = computed(() => (props.resumen && props.resumen.saldo_banco !== null ? props.resumen.saldo_banco - props.resumen.saldo_libro : null));
</script>

<template>
    <Head title="Conciliación bancaria" />
    <Encabezado titulo="Conciliación bancaria" bajada="Carga la cartola del banco y cruza cada movimiento con su asiento. Lo que calza en monto y fecha se concilia solo; lo demás se elige o se registra aquí (comisiones, intereses, cargos).">
        <template v-if="cuenta">
            <button v-if="puede('tesoreria.conciliacion-bancaria.editar')" class="btn btn-secundario" @click="automatica">Conciliar automáticamente</button>
            <button v-if="puede('tesoreria.conciliacion-bancaria.crear')" class="btn btn-primario" @click="cargando = true"><Icono nombre="mas" :tamano="18" /> Cargar cartola</button>
        </template>
    </Encabezado>

    <div v-if="!cuentas.length" class="tarjeta"><Vacio titulo="Sin cuentas bancarias" texto="Crea primero la cuenta en Tesorería → Cuentas bancarias." /></div>
    <template v-else>
        <div class="mb-6 grid gap-3 md:grid-cols-4">
            <select v-model="cuenta" class="campo h-11 md:col-span-2" aria-label="Cuenta bancaria"><option v-for="c in cuentas" :key="c.id" :value="c.id">{{ c.nombre }}</option></select>
            <select v-model="vista" class="campo h-11" aria-label="Vista"><option v-for="(n, k) in vistas" :key="k" :value="k">{{ n }}</option></select>
        </div>

        <div v-if="resumen" class="mb-6 grid gap-4 sm:grid-cols-4">
            <Kpi etiqueta="Saldo según cartola" :valor="resumen.saldo_banco === null ? 'Sin cartola' : pesos(resumen.saldo_banco)" />
            <Kpi etiqueta="Saldo en libros" :valor="pesos(resumen.saldo_libro)" />
            <Kpi etiqueta="Diferencia" :valor="diferencia === null ? '—' : pesos(diferencia)" :tono="diferencia ? 'naranja' : 'ok'" />
            <Kpi etiqueta="Movimientos por conciliar" :valor="resumen.pendientes" :tono="resumen.pendientes ? 'naranja' : 'ok'" />
        </div>

        <p v-for="e in errores" :key="e" class="mb-4 rounded-md bg-estado-error-bg px-4 py-3 text-[15px] text-estado-error">{{ e }}</p>

        <div class="tarjeta">
            <div class="overflow-x-auto">
                <table v-if="movimientos?.data.length" class="tabla">
                    <thead><tr><th>Fecha</th><th>Descripción</th><th class="text-right">Cargo</th><th class="text-right">Abono</th><th>{{ vista === 'pendiente' ? 'Asientos que calzan' : 'Asiento' }}</th><th class="w-px"></th></tr></thead>
                    <tbody>
                        <tr v-for="m in movimientos.data" :key="m.id">
                            <td class="num whitespace-nowrap">{{ fecha(m.fecha) }}</td>
                            <td><div>{{ m.descripcion }}</div><div v-if="m.referencia" class="num text-[13px] text-grafito">{{ m.referencia }}</div></td>
                            <td class="num whitespace-nowrap text-right">{{ m.monto < 0 ? pesos(-m.monto) : '' }}</td>
                            <td class="num whitespace-nowrap text-right">{{ m.monto > 0 ? pesos(m.monto) : '' }}</td>
                            <td class="text-[14px]">
                                <template v-if="vista === 'pendiente'">
                                    <div v-for="c in m.candidatas" :key="c.id" class="flex items-center gap-2 py-0.5">
                                        <button v-if="puede('tesoreria.conciliacion-bancaria.editar')" class="btn btn-secundario btn-sm" @click="post(m, 'conciliar', { linea_id: c.id })">Conciliar</button>
                                        <span class="text-grafito">N° {{ c.asiento }} · {{ fecha(c.fecha) }} · {{ c.glosa }}</span>
                                    </div>
                                    <span v-if="!m.candidatas.length" class="text-grafito">Ningún asiento con ese monto</span>
                                </template>
                                <Link v-else-if="m.asiento" :href="`/finanzas/asientos/${m.asiento.id}`" class="text-naranja-profundo">N° {{ m.asiento.numero }} · {{ m.asiento.glosa }}</Link>
                            </td>
                            <td class="whitespace-nowrap text-right">
                                <div class="flex justify-end gap-2">
                                    <template v-if="vista === 'pendiente'">
                                        <button v-if="puede('tesoreria.conciliacion-bancaria.crear')" class="btn btn-secundario btn-sm" @click="abrirRegistro(m)">Registrar asiento</button>
                                        <button v-if="puede('tesoreria.conciliacion-bancaria.editar')" class="btn btn-secundario btn-sm" @click="post(m, 'ignorar')">Ignorar</button>
                                    </template>
                                    <button v-else-if="puede('tesoreria.conciliacion-bancaria.eliminar')" class="btn btn-secundario btn-sm" @click="post(m, 'deshacer')">Deshacer</button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <Vacio v-else :titulo="vista === 'pendiente' ? 'Nada por conciliar' : 'Sin movimientos'" texto="Carga la cartola del banco (CSV o Excel) para empezar." />
            </div>
            <Paginacion v-if="movimientos" :datos="movimientos" nombre="movimientos" />
        </div>
    </template>

    <Modal :abierto="cargando" titulo="Cargar cartola" @cerrar="cargando = false">
        <p class="mb-4 text-[15px] text-grafito">Descarga la cartola o los últimos movimientos desde el banco en CSV o Excel. Se reconocen las columnas Fecha, Descripción, N° documento, Cargos, Abonos (o Monto) y Saldo. Si cargas la misma cartola dos veces, los movimientos no se duplican.</p>
        <Campo etiqueta="Archivo" id="archivo-cartola" :error="carga.errors.archivo" obligatorio>
            <input id="archivo-cartola" type="file" accept=".csv,.xlsx,text/csv" class="block w-full text-[15px]" @change="carga.archivo = ($event.target as HTMLInputElement).files?.[0] ?? null" />
        </Campo>
        <template #pie>
            <button class="btn btn-secundario" @click="cargando = false">Cancelar</button>
            <button class="btn btn-primario" :disabled="carga.processing || !carga.archivo" @click="importar">Cargar</button>
        </template>
    </Modal>

    <Modal :abierto="registrando !== null" titulo="Registrar asiento del movimiento" @cerrar="registrando = null">
        <p class="mb-4 text-[15px] text-grafito">{{ registrando?.descripcion }} · <strong class="num">{{ pesos(registrando?.monto) }}</strong>. Se registra el asiento contra el banco y el movimiento queda conciliado.</p>
        <form id="form-registro" class="grid gap-5" @submit.prevent="registrar">
            <Campo etiqueta="Contrapartida" id="contrapartida" :error="form.errors.cuenta_id" obligatorio>
                <select id="contrapartida" v-model="form.cuenta_id" class="campo h-11"><option :value="null">Elige</option><option v-for="c in contrapartidas" :key="c.id" :value="c.id">{{ c.codigo }} {{ c.nombre }}</option></select>
            </Campo>
            <Campo v-if="exigeCentro" etiqueta="Centro de costo" id="centro-registro" :error="form.errors.centro_costo_id" obligatorio>
                <select id="centro-registro" v-model="form.centro_costo_id" class="campo h-11"><option :value="null">Elige</option><option v-for="c in centros" :key="c.id" :value="c.id">{{ c.codigo }} {{ c.nombre }}</option></select>
            </Campo>
            <Campo etiqueta="Glosa" id="glosa-registro" :error="form.errors.glosa"><input id="glosa-registro" v-model="form.glosa" class="campo h-11" maxlength="200" /></Campo>
        </form>
        <template #pie>
            <button class="btn btn-secundario" @click="registrando = null">Cancelar</button>
            <button type="submit" form="form-registro" class="btn btn-primario" :disabled="form.processing || !form.cuenta_id">Registrar</button>
        </template>
    </Modal>
</template>
