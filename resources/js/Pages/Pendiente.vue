<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import Chip from '@/Components/Chip.vue';

defineProps<{ modulo: string; submodulo: string; fase: number }>();

const fases: Record<number, string> = {
    2: 'Documentos e imputación: carga del RCV y de XML, bandeja por imputar, reparto por centros de costo, aprobación y asiento automático.',
    3: 'Acreedores: préstamos, leasing y cuotas, boletas de honorarios con retención, impuestos y cotizaciones por pagar.',
    4: 'Tesorería: vencimientos, nóminas de pago, pagos parciales y anticipos, conciliación bancaria.',
    5: 'Cierre y reportes: cierre mensual, resultado por unidad y centro de costo, presupuesto contra real y cuadratura con el RCV.',
};
</script>

<template>
    <Head :title="submodulo" />
    <div class="tarjeta mx-auto max-w-2xl px-8 py-12 text-center">
        <p class="text-[15px] text-grafito">{{ modulo }}</p>
        <h1 class="titulo-ancho mt-1 text-[28px] font-bold">{{ submodulo }}</h1>
        <div class="mt-4"><Chip tono="info">Se entrega en la fase {{ fase }}</Chip></div>
        <p class="mx-auto mt-5 max-w-md text-grafito">{{ fases[fase] }}</p>
        <Link href="/" class="btn btn-oscuro mt-8 no-underline">Volver al inicio</Link>
    </div>
</template>
