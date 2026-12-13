<script setup>
import { ref, onMounted, onUnmounted, computed } from 'vue';
import Icon from '@/Components/Atoms/Icon.vue';

const LOW_TIME_MS = 5 * 60 * 1000;

const props = defineProps({
    // ISO strings from the server: when time runs out, and the server's clock when the page was rendered
    deadline: {
        type: String,
        required: true,
    },
    serverTime: {
        type: String,
        required: true,
    },
});

const emit = defineEmits(['timeout']);

const timeLeft = ref(0);
let timer = null;

// The student's device clock can be wrong. Measure how far it is from the server once,
// then count down against server time so every student gets the same deadline.
const clockOffset = new Date(props.serverTime).getTime() - Date.now();

const calculateTimeLeft = () => {
    const end = new Date(props.deadline).getTime();
    const now = Date.now() + clockOffset;
    const diff = end - now;

    if (diff <= 0) {
        timeLeft.value = 0;
        emit('timeout');
        clearInterval(timer);
    } else {
        timeLeft.value = diff;
    }
};

const formattedTime = computed(() => {
    const totalSeconds = Math.floor(timeLeft.value / 1000);
    const hours = Math.floor(totalSeconds / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = totalSeconds % 60;

    return `${hours.toString().padStart(2, '0')}:${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
});

const isLow = computed(() => timeLeft.value < LOW_TIME_MS);

onMounted(() => {
    calculateTimeLeft();
    timer = setInterval(calculateTimeLeft, 1000);
});

onUnmounted(() => {
    clearInterval(timer);
});
</script>

<template>
    <div
        role="timer"
        :class="[
            'flex shrink-0 items-center gap-2 rounded-md border px-2.5 py-1.5 font-form text-sm font-semibold tabular-nums sm:px-3 sm:text-base',
            isLow ? 'border-pen/40 bg-pen/10 text-pen' : 'border-rule bg-paper text-ink',
        ]"
    >
        <Icon name="clock" class="size-4 shrink-0" />
        <span class="sr-only">Sisa waktu</span>
        <span>{{ formattedTime }}</span>
    </div>
</template>
